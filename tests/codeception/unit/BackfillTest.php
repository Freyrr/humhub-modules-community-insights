<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\communityInsights\models\DailyValue;
use humhub\modules\communityInsights\services\Backfill;
use humhub\modules\communityInsights\services\FileCategory;
use humhub\modules\communityInsights\services\Metrics;
use humhub\modules\user\models\User;
use Yii;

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
}
