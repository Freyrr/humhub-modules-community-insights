<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\communityInsights\models\DailyValue;
use humhub\modules\communityInsights\services\Backfill;
use humhub\modules\communityInsights\services\FileCategory;
use humhub\modules\communityInsights\services\Health;
use humhub\modules\communityInsights\services\Metrics;
use humhub\modules\user\models\User;
use Yii;
use yii\db\Query;

/**
 * The rebuild of the history from the creation dates of HumHub.
 */
class BackfillTest extends InsightsTestCase
{
    public function testRebuildsFlowsAndRunningTotalsBeforeTheInstallation(): void
    {
        $this->module()->settings->set('firstDay', '2026-01-01');
        Yii::$app->db->createCommand()->update('user', ['created_at' => '2025-06-01 10:00:00'])->execute();
        Yii::$app->db->createCommand()->update('user', ['created_at' => '2025-06-03 10:00:00'], ['id' => [2, 3]])->execute();
        $this->file('application/zip', 100, '2025-06-01 09:00:00', 'a.zip');
        $this->file('application/zip', 50, '2025-06-03 09:00:00', 'b.zip');
        $this->file('application/zip', 10, '2026-02-01 09:00:00', 'c.zip');

        $result = (new Backfill($this->module()))->run(false, strtotime('2026-03-01 12:00'));

        $users = (int)User::find()->where(['!=', 'status', User::STATUS_SOFT_DELETED])->count();
        $this->assertSame($users - 2, $this->stored('2025-06-01', Metrics::USERS_NEW));
        $this->assertSame($users - 2, $this->stored('2025-06-01', Metrics::USERS_TOTAL));
        $this->assertSame(2, $this->stored('2025-06-03', Metrics::USERS_NEW));
        $this->assertSame($users, $this->stored('2025-06-03', Metrics::USERS_TOTAL));
        $this->assertSame(DailyValue::SOURCE_REBUILT, $this->source('2025-06-03', Metrics::USERS_TOTAL));
        // Totals only on the days they change.
        $this->assertNull($this->stored('2025-06-02', Metrics::USERS_TOTAL));
        $this->assertSame(150, $this->stored('2025-06-03', Metrics::FILES_SIZE, FileCategory::ARCHIVE));
        // After the installation, on a day without measured values: rebuilt too.
        $this->assertSame(10, $this->stored('2026-02-01', Metrics::FILES_NEW_SIZE, FileCategory::ARCHIVE));
        $this->assertSame(160, $this->stored('2026-02-01', Metrics::FILES_SIZE, FileCategory::ARCHIVE));
        // The first day with anything created (spaces and content of the fixtures are older).
        $this->assertLessThanOrEqual('2025-06-01', $result['from']);
        $this->assertGreaterThan(0, (int)$this->module()->settings->getUncached('backfillAt'));
    }

    public function testRebuildsWhoWrites(): void
    {
        $this->module()->settings->set('firstDay', '2026-01-01');
        // One comment of user 2 on the first content of the fixtures.
        $contentId = (int)(new \yii\db\Query())->from('content')->min('id');
        Yii::$app->db->createCommand()->insert('comment', [
            'content_id' => $contentId,
            'message' => 'Backfill test',
            'created_by' => 2,
            'created_at' => '2026-02-10 10:00:00',
        ])->execute();

        (new Backfill($this->module()))->run(false, strtotime('2026-03-01 12:00'));

        $this->assertGreaterThanOrEqual(1, $this->stored('2026-02-10', Metrics::AUTHORS_DAY));
        // Still in the 30-day window 20 days later; rebuilt like the flows.
        $this->assertGreaterThanOrEqual(1, $this->stored('2026-03-01', Metrics::AUTHORS_MONTH) ?? $this->stored('2026-02-28', Metrics::AUTHORS_MONTH));
        $this->assertSame(DailyValue::SOURCE_REBUILT, $this->source('2026-02-10', Metrics::AUTHORS_DAY));
    }

    public function testWhoWritesIsRebuiltAlsoBeforeTheFirstDay(): void
    {
        // firstDay comes from the oldest rows (the users of June 2025
        // here). A comment written before it is an anomaly the first year
        // catches anyway: the engagement must reach it too.
        Yii::$app->db->createCommand()->update('user', ['created_at' => '2025-06-01 10:00:00'])->execute();
        $contentId = (int)(new \yii\db\Query())->from('content')->min('id');
        Yii::$app->db->createCommand()->insert('comment', [
            'content_id' => $contentId,
            'message' => 'Backfill test',
            'created_by' => 2,
            'created_at' => '2025-05-20 10:00:00',
        ])->execute();

        (new Backfill($this->module()))->run(false, strtotime('2026-03-01 12:00'));

        $this->assertGreaterThanOrEqual(1, $this->stored('2025-05-20', Metrics::AUTHORS_DAY));
        $this->assertSame(DailyValue::SOURCE_REBUILT, $this->source('2025-05-20', Metrics::AUTHORS_DAY));
    }

    public function testMeasuredValuesAreNeverReplaced(): void
    {
        $this->module()->settings->set('firstDay', '2026-01-01');
        Yii::$app->db->createCommand()->update('user', ['created_at' => '2025-06-01 10:00:00'])->execute();
        $this->value('2025-06-01', Metrics::USERS_NEW, 999);
        $this->value('2025-06-01', Metrics::USERS_TOTAL, 888);

        (new Backfill($this->module()))->run(false, strtotime('2026-03-01 12:00'));

        $this->assertSame(999, $this->stored('2025-06-01', Metrics::USERS_NEW));
        $this->assertSame(888, $this->stored('2025-06-01', Metrics::USERS_TOTAL));
        $this->assertSame(DailyValue::SOURCE_MEASURED, $this->source('2025-06-01', Metrics::USERS_TOTAL));
    }

    public function testRebuiltValuesAfterYesterdayAreDeletedOnReplace(): void
    {
        $this->value('2026-03-05', Metrics::USERS_NEW, 5, '', DailyValue::SOURCE_REBUILT);

        (new Backfill($this->module()))->run(true, strtotime('2026-03-01 12:00'));

        $this->assertNull($this->stored('2026-03-05', Metrics::USERS_NEW));
    }

    public function testReplaceRebuildsOnlyTheRebuiltValues(): void
    {
        $this->module()->settings->set('firstDay', '2026-01-01');
        $this->value('2020-01-01', Metrics::USERS_NEW, 5, '', DailyValue::SOURCE_REBUILT);
        $this->value('2020-01-02', Metrics::USERS_NEW, 7);

        (new Backfill($this->module()))->run(true, strtotime('2026-03-01 12:00'));

        $this->assertNull($this->stored('2020-01-01', Metrics::USERS_NEW));
        $this->assertSame(7, $this->stored('2020-01-02', Metrics::USERS_NEW));
    }

    public function testRebuildingAgainGivesTheSameValues(): void
    {
        $this->module()->settings->set('firstDay', '2026-01-01');
        Yii::$app->db->createCommand()->update('user', ['created_at' => '2025-06-01 10:00:00'])->execute();
        $this->file('application/zip', 100, '2025-06-01 09:00:00', 'a.zip');
        $this->value('2026-01-05', Metrics::USERS_TOTAL, 999);
        $now = strtotime('2026-03-01 12:00');

        (new Backfill($this->module()))->run(true, $now);
        $first = $this->table();
        (new Backfill($this->module()))->run(true, $now);
        (new Backfill($this->module()))->run(false, $now);

        $this->assertNotEmpty($first);
        $this->assertSame($first, $this->table());
        $this->assertSame(999, $this->stored('2026-01-05', Metrics::USERS_TOTAL));
    }

    public function testARebuildRequestedWhileAnotherRunsIsNotLost(): void
    {
        $this->module()->settings->set('firstDay', '2026-01-01');
        Yii::$app->db->createCommand()->update('user', ['created_at' => '2025-06-01 10:00:00'])->execute();
        $now = strtotime('2026-03-01 12:00');
        // Another worker holds the lock: this request is not run now...
        $this->assertTrue(Yii::$app->mutex->acquire('community-insights-backfill'));
        try {
            $this->assertNull((new Backfill($this->module()))->run(true, $now));
        } finally {
            Yii::$app->mutex->release('community-insights-backfill');
        }
        $this->assertSame('1', $this->module()->settings->getUncached(Backfill::SETTING_AGAIN));
        $this->assertNull($this->stored('2025-06-01', Metrics::USERS_NEW));

        // ...the running one starts over at its end and clears the request.
        $this->assertNotNull((new Backfill($this->module()))->run(true, $now));
        $this->assertNull($this->module()->settings->getUncached(Backfill::SETTING_AGAIN));
        $this->assertNotNull($this->stored('2025-06-01', Metrics::USERS_NEW));
    }

    public function testRequestsAreNotQueuedTwice(): void
    {
        $settings = $this->module()->settings;
        $now = time();

        // Waiting in the queue: nothing more is queued.
        $settings->set(Backfill::SETTING_QUEUED, $now - 60);
        $this->assertSame(Backfill::STATE_QUEUED, Backfill::state($this->module(), $now)['state']);
        $this->assertSame(Backfill::QUEUE_PENDING, Backfill::queue($this->module(), true, $now));
        $this->assertNull($settings->getUncached('backfillAt'));

        // Running (the lock is held): the running one starts over.
        $settings->set(Backfill::SETTING_STARTED, $now - 30);
        $this->assertTrue(Yii::$app->mutex->acquire('community-insights-backfill'));
        try {
            $this->assertSame(Backfill::STATE_RUNNING, Backfill::state($this->module(), $now)['state']);
            $this->assertSame(Backfill::QUEUE_AGAIN, Backfill::queue($this->module(), true, $now));
            $this->assertSame('1', $settings->getUncached(Backfill::SETTING_AGAIN));
        } finally {
            Yii::$app->mutex->release('community-insights-backfill');
        }

        // Started but the lock is free: the worker died, a new request is queued
        // (the queue of the tests runs it at once).
        $this->assertSame(Backfill::STATE_IDLE, Backfill::state($this->module(), $now)['state']);
        $this->assertSame(Backfill::QUEUE_ADDED, Backfill::queue($this->module(), true, $now));
        $this->assertSame(Backfill::STATE_IDLE, Backfill::state($this->module())['state']);
        $this->assertNotNull($settings->getUncached('backfillAt'));
        $this->assertNull($settings->getUncached(Backfill::SETTING_QUEUED));
        $this->assertNull($settings->getUncached(Backfill::SETTING_AGAIN));
    }

    public function testAFailedRebuildIsReported(): void
    {
        $settings = $this->module()->settings;
        $settings->set('backfillAt', strtotime('2026-01-01'));
        $settings->set(Backfill::SETTING_FAILED, strtotime('2026-03-01 12:00'));

        $this->assertSame(Backfill::STATE_FAILED, Backfill::state($this->module())['state']);
        $texts = array_column((new Health($this->module()))->warnings(), 'text');
        $this->assertNotEmpty(array_filter($texts, static fn($t) => str_contains($t, 'The rebuild of the history failed')));

        // A queued rebuild hides the failure until it ends.
        $settings->set(Backfill::SETTING_QUEUED, time());
        $this->assertSame(Backfill::STATE_QUEUED, Backfill::state($this->module())['state']);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function table(): array
    {
        return (new Query())->select(['day', 'metric', 'dimension', 'value', 'source'])->from(DailyValue::tableName())
            ->orderBy(['day' => SORT_ASC, 'metric' => SORT_ASC, 'dimension' => SORT_ASC])->all();
    }

    public function testDataImportedDuringARebuildIsIncludedWhateverItWasStartedWith(): void
    {
        $day = '2026-02-10';
        $this->file('application/zip', 100, $day . ' 09:00:00', 'a.zip');
        // At the end of the first pass: an import, and a rebuild requested.
        $passes = 0;
        $import = function ($event) use (&$passes, $day): void {
            if ($event->sender->name === 'backfillAt' && ++$passes === 1) {
                $this->file('application/zip', 50, $day . ' 10:00:00', 'b.zip');
                $this->module()->settings->set(Backfill::SETTING_AGAIN, 1);
            }
        };
        $events = [\yii\db\BaseActiveRecord::EVENT_AFTER_INSERT, \yii\db\BaseActiveRecord::EVENT_AFTER_UPDATE];
        foreach ($events as $name) {
            \yii\base\Event::on(\yii\db\BaseActiveRecord::class, $name, $import);
        }
        try {
            // Without "replace", as on installation.
            (new Backfill($this->module()))->run(false, strtotime('2026-03-01 12:00'));
        } finally {
            foreach ($events as $name) {
                \yii\base\Event::off(\yii\db\BaseActiveRecord::class, $name, $import);
            }
        }

        $this->assertGreaterThan(0, $passes);
        $this->assertSame(150, $this->stored($day, Metrics::FILES_NEW_SIZE, FileCategory::ARCHIVE));
        $this->assertSame(150, $this->stored($day, Metrics::FILES_SIZE, FileCategory::ARCHIVE));
    }
}
