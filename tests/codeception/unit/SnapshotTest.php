<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\communityInsights\models\ActiveDay;
use humhub\modules\communityInsights\models\DailyValue;
use humhub\modules\communityInsights\models\Sample;
use humhub\modules\communityInsights\services\Collector;
use humhub\modules\communityInsights\services\DailyStore;
use humhub\modules\communityInsights\services\FileCategory;
use humhub\modules\communityInsights\services\Metrics;
use humhub\modules\communityInsights\services\Snapshot;
use humhub\modules\content\models\Content;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use Yii;
use yii\db\Query;

/**
 * The daily run: totals of the day, days that ended, cleanup.
 */
class SnapshotTest extends InsightsTestCase
{
    public function testTotalsMatchTheTablesOfHumHub(): void
    {
        $this->file('image/png', 1000, '2024-01-01 10:00:00', 'a.png');
        $this->file('image/jpeg', 500, '2024-01-01 10:00:00', 'b.jpg');
        $this->file('application/pdf', 300, '2024-01-02 10:00:00', 'c.pdf');

        $totals = (new Collector())->totals();

        $this->assertSame((int)User::find()->where(['!=', 'status', User::STATUS_SOFT_DELETED])->count(), $totals[Metrics::USERS_TOTAL]['']);
        $this->assertSame((int)User::find()->where(['status' => User::STATUS_NEED_APPROVAL])->count(), $totals[Metrics::USERS_STATUS]['need_approval']);
        $this->assertSame((int)User::find()->where(['status' => User::STATUS_ENABLED, 'last_login' => null])->count(), $totals[Metrics::USERS_NEVER_LOGGED_IN]['']);
        $this->assertSame((int)Space::find()->count(), $totals[Metrics::SPACES_TOTAL]['']);
        $this->assertSame((int)Space::find()->count(), array_sum($totals[Metrics::SPACES_VISIBILITY]));
        $this->assertSame(
            (int)Content::find()->where(['object_model' => Post::class, 'state' => Content::STATE_PUBLISHED])->count(),
            $totals[Metrics::CONTENT_TOTAL][Post::class],
        );
        $this->assertSame((int)(new Query())->from('comment')->count(), $totals[Metrics::COMMENTS_TOTAL]['']);
        $this->assertSame(2 + $this->filesBefore(FileCategory::IMAGE), $totals[Metrics::FILES_COUNT][FileCategory::IMAGE]);
        $this->assertSame(1500 + $this->sizeBefore(FileCategory::IMAGE), $totals[Metrics::FILES_SIZE][FileCategory::IMAGE]);
        $this->assertSame(1 + $this->filesBefore(FileCategory::PDF), $totals[Metrics::FILES_COUNT][FileCategory::PDF]);
        $this->assertSame(FileCategory::ALL, array_keys($totals[Metrics::FILES_COUNT]));
    }

    public function testFlowsCountWhatWasCreatedPerDay(): void
    {
        $day = '2024-03-05';
        $this->file('video/mp4', 4000, $day . ' 08:00:00', 'a.mp4');
        $this->file('video/mp4', 1000, $day . ' 23:59:59', 'b.mp4');
        $this->file('video/mp4', 1000, '2024-03-06 00:00:00', 'c.mp4');
        $post = $this->post($day . ' 12:00:00');

        $flows = (new Collector())->flows($day, $day);

        $this->assertSame([$day], array_keys($flows));
        $this->assertSame(2, $flows[$day][Metrics::FILES_NEW][FileCategory::VIDEO]);
        $this->assertSame(5000, $flows[$day][Metrics::FILES_NEW_SIZE][FileCategory::VIDEO]);
        $this->assertSame(1, $flows[$day][Metrics::CONTENT_NEW][Post::class]);

        // A draft is not counted.
        Content::updateAll(['state' => Content::STATE_DRAFT], ['id' => $post->content->id]);
        $this->assertArrayNotHasKey(Metrics::CONTENT_NEW, (new Collector())->flows($day, $day)[$day]);
    }

    public function testRunRecordsTotalsAndCompletesEndedDays(): void
    {
        $now = strtotime('today 18:00');
        $today = date('Y-m-d', $now);
        $yesterday = self::day(-1, $now);
        $this->module()->settings->set('firstDay', self::day(-3, $now));
        $this->post($yesterday . ' 09:00:00');
        $this->file('audio/mpeg', 700, $yesterday . ' 10:00:00', 'a.mp3');
        // Active users: yesterday 2, over 7 days 3, over 30 days 4.
        foreach ([[$yesterday, 1], [$yesterday, 2], [self::day(-4, $now), 3], [self::day(-20, $now), 4]] as [$day, $user]) {
            (new ActiveDay(['day' => $day, 'user_id' => $user]))->save(false);
        }
        // Hourly samples: 6 at least (a quarter of the day) make a complete day.
        $this->module()->settings->set('sampleInterval', 60);
        foreach ([[3, 1], [7, 2], [5, 3], [5, 4], [5, 5], [5, 6]] as [$users, $hour]) {
            (new Sample(['sampled_at' => "$yesterday 0$hour:00:00", 'users' => $users, 'active_users' => 1, 'guests' => 2, 'sessions' => $users + 2]))->save(false);
        }

        $result = (new Snapshot($this->module()))->run($now);

        $this->assertSame(3, $result['completedDays']);
        $this->assertSame((int)User::find()->where(['!=', 'status', User::STATUS_SOFT_DELETED])->count(), $this->stored($today, Metrics::USERS_TOTAL));
        $this->assertSame(DailyValue::SOURCE_MEASURED, $this->source($today, Metrics::USERS_TOTAL));
        $this->assertSame(1, $this->stored($yesterday, Metrics::CONTENT_NEW, Post::class));
        $this->assertSame(700, $this->stored($yesterday, Metrics::FILES_NEW_SIZE, FileCategory::AUDIO));
        $this->assertSame(2, $this->stored($yesterday, Metrics::ACTIVE_DAY));
        $this->assertSame(3, $this->stored($yesterday, Metrics::ACTIVE_WEEK));
        $this->assertSame(4, $this->stored($yesterday, Metrics::ACTIVE_MONTH));
        $this->assertSame(7, $this->stored($yesterday, Metrics::ONLINE_MAX));
        $this->assertSame(5, $this->stored($yesterday, Metrics::ONLINE_AVG));
        $this->assertSame(2, $this->stored($yesterday, Metrics::ONLINE_GUESTS_MAX));
        // A day without samples has no online figures and no active users (not 0).
        $this->assertNull($this->stored(self::day(-2, $now), Metrics::ONLINE_MAX));
        $this->assertNull($this->stored(self::day(-2, $now), Metrics::ACTIVE_DAY));
        // What was created: measured for yesterday, rebuilt for the days the
        // run missed (counted later, without what was deleted since).
        $this->assertSame(DailyValue::SOURCE_MEASURED, $this->source($yesterday, Metrics::CONTENT_NEW, Post::class));
        $this->module()->settings->delete('lastCompletedDay');
        $this->post(self::day(-2, $now) . ' 09:00:00');
        (new Snapshot($this->module()))->run($now);
        $this->assertSame(1, $this->stored(self::day(-2, $now), Metrics::CONTENT_NEW, Post::class));
        $this->assertSame(DailyValue::SOURCE_REBUILT, $this->source(self::day(-2, $now), Metrics::CONTENT_NEW, Post::class));
        $this->assertSame(DailyValue::SOURCE_MEASURED, $this->source($yesterday, Metrics::ONLINE_MAX));
        // Before the installation: nothing (the rebuild fills it).
        $this->assertNull($this->stored(self::day(-4, $now), Metrics::ACTIVE_DAY));
        $this->assertSame($yesterday, $this->module()->settings->getUncached('lastCompletedDay'));

        // The next day only the day that ended since.
        for ($hour = 10; $hour < 16; $hour++) {
            (new Sample(['sampled_at' => "$today $hour:00:00", 'users' => 1, 'active_users' => 1, 'guests' => 0, 'sessions' => 1]))->save(false);
        }
        $result = (new Snapshot($this->module()))->run($now + 86400);
        $this->assertSame(1, $result['completedDays']);
        $this->assertNotNull($this->stored($today, Metrics::ACTIVE_DAY));
    }

    public function testDaysFilledLateLeaveOutActiveUsersAlreadyDeleted(): void
    {
        $now = strtotime('today 18:00');
        $this->module()->settings->set('firstDay', self::day(-60, $now));
        $late = self::day(-31, $now);
        $this->module()->settings->set('sampleInterval', 60);
        for ($hour = 10; $hour < 16; $hour++) {
            (new Sample(['sampled_at' => "$late $hour:00:00", 'users' => 4, 'active_users' => 2, 'guests' => 0, 'sessions' => 4]))->save(false);
        }
        (new ActiveDay(['day' => $late, 'user_id' => 1]))->save(false);
        $this->module()->activeDayRetentionDays = 40;

        try {
            (new Snapshot($this->module()))->run($now);
        } finally {
            $this->module()->activeDayRetentionDays = 62;
        }

        // Its day and week are still kept; its month starts 60 days ago.
        $this->assertSame(1, $this->stored($late, Metrics::ACTIVE_DAY));
        $this->assertSame(1, $this->stored($late, Metrics::ACTIVE_WEEK));
        $this->assertNull($this->stored($late, Metrics::ACTIVE_MONTH));
        $this->assertSame(4, $this->stored($late, Metrics::ONLINE_MAX));
    }

    public function testADayWithTooFewSamplesHasNoActivity(): void
    {
        $now = strtotime('today 18:00');
        $yesterday = self::day(-1, $now);
        $this->module()->settings->set('firstDay', $yesterday);
        // Every 10 minutes 144 samples are expected: 2 are not a day.
        foreach ([22, 23] as $hour) {
            (new Sample(['sampled_at' => "$yesterday $hour:00:00", 'users' => 9, 'active_users' => 2, 'guests' => 0, 'sessions' => 9]))->save(false);
        }
        (new ActiveDay(['day' => $yesterday, 'user_id' => 1]))->save(false);

        (new Snapshot($this->module()))->run($now);

        $this->assertNull($this->stored($yesterday, Metrics::ONLINE_MAX));
        $this->assertNull($this->stored($yesterday, Metrics::ACTIVE_DAY));
        // Reactivations and cohorts read the same sparse active days: left
        // out as well.
        $this->assertNull($this->stored($yesterday, Metrics::USERS_REACTIVATED));
        $cohortRows = (int)(new \yii\db\Query())->from(\humhub\modules\communityInsights\models\DailyValue::tableName())
            ->where(['day' => $yesterday, 'metric' => Metrics::COHORT_SIZE])->count();
        $this->assertSame(0, $cohortRows);
        // The other figures of the day are recorded as usual.
        $this->assertNotNull($this->stored(date('Y-m-d', $now), Metrics::USERS_TOTAL));
    }

    public function testADayWithEnoughSamplesHasReactivationsAndCohorts(): void
    {
        $now = strtotime('today 18:00');
        $yesterday = self::day(-1, $now);
        $this->module()->settings->set('firstDay', $yesterday);
        // 144 samples expected, 40 are enough.
        for ($i = 0; $i < 40; $i++) {
            (new Sample(['sampled_at' => "$yesterday 10:" . ($i % 60) . ':00', 'users' => 3, 'active_users' => 1, 'guests' => 0, 'sessions' => 3]))->save(false);
        }
        (new ActiveDay(['day' => $yesterday, 'user_id' => 1]))->save(false);

        (new Snapshot($this->module()))->run($now);

        $this->assertNotNull($this->stored($yesterday, Metrics::USERS_REACTIVATED));
        $sizes = (new \yii\db\Query())->select('dimension')->from(\humhub\modules\communityInsights\models\DailyValue::tableName())
            ->where(['day' => $yesterday, 'metric' => Metrics::COHORT_SIZE])->count();
        $this->assertGreaterThan(0, (int)$sizes);
    }

    public function testADayIsCountedShortlyAfterMidnightAndOnce(): void
    {
        $module = $this->module();
        $day = static fn(string $time): int => strtotime('2026-02-10 ' . $time);
        $this->assertFalse(Snapshot::queueIfDue($module, $day('00:30:00')), 'Recording not started');
        $module->settings->set('firstDay', '2026-02-10');
        $this->assertFalse(Snapshot::queueIfDue($module, $day('00:30:00')), 'Installed today');
        $module->settings->set('firstDay', '2026-02-01');
        $module->settings->set('lastCompletedDay', '2026-02-08');
        $this->assertFalse(Snapshot::queueIfDue($module, $day('00:04:59')), 'The last requests are not recorded yet');
        $this->assertTrue(Snapshot::queueIfDue($module, $day('00:05:00')));
        // The run was queued: not again at every minute, even when it did not count the day.
        $module->settings->set('lastCompletedDay', '2026-02-08');
        $this->assertFalse(Snapshot::queueIfDue($module, $day('00:06:00')));
        // The next day, and after days without cron jobs, at any hour.
        $this->assertTrue(Snapshot::queueIfDue($module, strtotime('2026-02-11 00:05:00')));
        $module->settings->set('lastCompletedDay', '2026-02-10');
        $this->assertTrue(Snapshot::queueIfDue($module, strtotime('2026-02-15 14:20:00')));
        // A clock that was ahead for a while.
        $module->settings->set('lastCompletedDay', '2026-02-10');
        $module->settings->set(Snapshot::SETTING_QUEUED, '2031-01-01');
        $this->assertTrue(Snapshot::queueIfDue($module, strtotime('2026-02-15 14:21:00')));
        // Counted already by the daily cron job.
        $module->settings->set('lastCompletedDay', '2026-02-15');
        $this->assertFalse(Snapshot::queueIfDue($module, strtotime('2026-02-16 09:00:00')));
    }

    public function testTheRunOfTheNightAndTheOneOfTheDayAgree(): void
    {
        $this->module()->settings->set('firstDay', '2026-02-01');
        $this->module()->settings->set('lastCompletedDay', '2026-02-08');
        $this->post('2026-02-09 10:00:00');
        (new Snapshot($this->module()))->run(strtotime('2026-02-10 00:05:00'));
        $this->assertSame('2026-02-09', $this->module()->settings->getUncached('lastCompletedDay'));
        $this->assertSame(1, $this->stored('2026-02-09', Metrics::CONTENT_NEW, Post::class));
        $total = $this->stored('2026-02-09', Metrics::CONTENT_TOTAL, Post::class);
        $this->assertSame($total, $this->stored('2026-02-10', Metrics::CONTENT_TOTAL, Post::class));

        // At 18:00 the totals of the day are updated, and yesterday stays.
        $this->post('2026-02-10 11:00:00');
        (new Snapshot($this->module()))->run(strtotime('2026-02-10 18:00:00'));
        $this->assertSame($total, $this->stored('2026-02-09', Metrics::CONTENT_TOTAL, Post::class));
        $this->assertSame($total + 1, $this->stored('2026-02-10', Metrics::CONTENT_TOTAL, Post::class));
        $this->assertNull($this->stored('2026-02-10', Metrics::CONTENT_NEW, Post::class));
    }

    public function testRunTwiceOnTheSameDayUpdatesTheTotals(): void
    {
        $now = time();
        $snapshot = new Snapshot($this->module());
        $snapshot->run($now);
        $before = $this->stored(date('Y-m-d', $now), Metrics::SPACES_TOTAL);
        Yii::$app->db->createCommand()->update('space', ['status' => Space::STATUS_ARCHIVED], ['id' => 1])->execute();

        $snapshot->run($now + 60);

        $this->assertSame($before, $this->stored(date('Y-m-d', $now), Metrics::SPACES_TOTAL));
        $this->assertSame(
            (int)Space::find()->where(['status' => Space::STATUS_ARCHIVED])->count(),
            $this->stored(date('Y-m-d', $now), Metrics::SPACES_STATUS, 'archived'),
        );
    }

    public function testRunDeletesOldSamplesAndActiveDays(): void
    {
        $now = time();
        $this->module()->settings->set('sampleRetentionDays', 30);
        (new Sample(['sampled_at' => date('Y-m-d H:i:s', $now - 31 * 86400)]))->save(false);
        (new Sample(['sampled_at' => date('Y-m-d H:i:s', $now - 29 * 86400)]))->save(false);
        (new ActiveDay(['day' => self::day(-70, $now), 'user_id' => 1]))->save(false);
        (new ActiveDay(['day' => self::day(-40, $now), 'user_id' => 1]))->save(false);

        $result = (new Snapshot($this->module()))->run($now);

        $this->assertSame(1, $result['samplesDeleted']);
        $this->assertSame(1, $result['activeDaysDeleted']);
        $this->assertSame(1, (int)Sample::find()->count());
        $this->assertSame(1, (int)ActiveDay::find()->count());
    }

    public function testDeletingAUserDeletesItsActiveDays(): void
    {
        $rule = Yii::$app->db->createCommand('SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = :name', [':name' => 'fk_community_insights_active_day_user'])->queryScalar();

        $this->assertSame('CASCADE', $rule);
    }

    private function post(string $createdAt): Post
    {
        $this->becomeUser('User2');
        $post = new Post(Space::findOne(['id' => 2]), ['message' => 'Insights test']);
        $this->assertTrue($post->save());
        Content::updateAll(['created_at' => $createdAt], ['id' => $post->content->id]);

        return $post;
    }

    private function filesBefore(string $category): int
    {
        return $this->filesOf($category)[0];
    }

    private function sizeBefore(string $category): int
    {
        return $this->filesOf($category)[1];
    }

    /**
     * Files of the fixtures in a category, other than the test files.
     *
     * @return array{0: int, 1: int}
     */
    private function filesOf(string $category): array
    {
        $count = 0;
        $size = 0;
        foreach ((new Query())->from('file')->where(['NOT LIKE', 'guid', 'test-%', false])->all() as $row) {
            if (FileCategory::of($row['mime_type'], $row['file_name']) === $category) {
                $count++;
                $size += (int)$row['size'];
            }
        }

        return [$count, $size];
    }

    public function testTheTotalOfYesterdayIsTheOneAtMidnight(): void
    {
        $today = date('Y-m-d');
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $module = Yii::$app->getModule('community-insights');
        $module->settings->set('firstDay', date('Y-m-d', strtotime('-5 days')));
        $module->settings->delete('lastCompletedDay');
        $db = Yii::$app->db;
        $db->createCommand()->update('space', ['created_at' => '2020-01-01 10:00:00'])->execute();
        $count = (int)(new Query())->from('space')->count();
        // The run of yesterday at 18:00 missed the space created in the evening.
        DailyStore::put($yesterday, [Metrics::SPACES_TOTAL => ['' => $count - 2]]);
        $ids = (new Query())->select('id')->from('space')->orderBy('id')->limit(2)->column();
        $db->createCommand()->update('space', ['created_at' => $yesterday . ' 21:00:00'], ['id' => $ids[0]])->execute();
        $db->createCommand()->update('space', ['created_at' => $today . ' 00:00:01'], ['id' => $ids[1]])->execute();

        (new Snapshot())->run();

        $this->assertSame($count - 1, $this->stored($yesterday, Metrics::SPACES_TOTAL));
        $this->assertSame($count, $this->stored($today, Metrics::SPACES_TOTAL));
        $this->assertSame(1, $this->stored($yesterday, Metrics::SPACES_NEW));
        // What has no creation date is not touched.
        $this->assertNull($this->stored($yesterday, Metrics::USERS_NEVER_LOGGED_IN));
    }

}
