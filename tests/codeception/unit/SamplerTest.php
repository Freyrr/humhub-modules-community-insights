<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\communityInsights\models\ActiveDay;
use humhub\modules\communityInsights\models\Sample;
use humhub\modules\communityInsights\services\Sampler;
use Yii;

/**
 * Samples of the sessions: users online, active users, guests, and the
 * users active per day.
 */
class SamplerTest extends InsightsTestCase
{
    public function testCountsOnlineActiveAndGuests(): void
    {
        $now = strtotime('today 12:00');
        $this->session(1, $now - 60);          // active
        $this->session(1, $now - 120);         // same user, second session
        $this->session(2, $now - 10 * 60);     // online, not active
        $this->session(null, $now - 30);       // guest
        $this->session(3, $now - self::TIMEOUT - 3600); // expired

        $counts = (new Sampler($this->module()))->count($now);

        $this->assertSame(['sessions' => 4, 'users' => 2, 'active_users' => 1, 'guests' => 1, 'max_expire' => $now - 30 + self::TIMEOUT], $counts);
    }

    public function testActiveMinutesAreConfigurable(): void
    {
        $now = strtotime('today 12:00');
        $this->session(2, $now - 10 * 60);
        $this->module()->settings->set('activeMinutes', 15);

        $this->assertSame(1, (new Sampler($this->module()))->count($now)['active_users']);
    }

    public function testSampleStoresTheCounts(): void
    {
        $now = strtotime('today 12:00');
        $this->session(1, $now - 60);
        $this->session(2, $now - 15 * 60);

        $sample = (new Sampler($this->module()))->sample($now);

        $this->assertSame(date('Y-m-d H:i:s', $now), $sample->sampled_at);
        $this->assertSame(2, (int)Sample::findOne($sample->id)->users);
        $this->assertSame($now, (int)$this->module()->settings->getUncached('lastSampleAt'));
    }

    public function testFirstRunRecordsTheUsersActiveInTheLastDay(): void
    {
        $now = strtotime('today 00:10');
        $this->session(1, $now - 60);
        // Last request yesterday at 23:55: active yesterday, online now.
        $this->session(2, $now - 15 * 60);
        // Expired an hour ago, last request before midnight: yesterday.
        $this->session(3, $now - self::TIMEOUT - 3600);
        // Last request two days ago: not recorded.
        $this->session(4, $now - 2 * 86400);

        (new Sampler($this->module()))->sampleIfDue($now);

        $this->assertSame([
            [date('Y-m-d', $now), 1],
            [date('Y-m-d', $now - 86400), 2],
            [date('Y-m-d', $now - 86400), 3],
        ], $this->activeDays());
        $this->assertSame($now, (int)$this->module()->settings->getUncached('lastActiveDaysAt'));
    }

    public function testActiveDaysAreRecordedAtEveryCronRun(): void
    {
        $this->module()->settings->set('sampleInterval', 60);
        $sampler = new Sampler($this->module());
        $midnight = strtotime('today 00:00');

        // 23:59:20: a request; the cron run of 23:59:40 sees it.
        $this->session(1, $midnight - 40);
        $sampler->sampleIfDue($midnight - 20);
        // 00:00:30: a new request of the same session, seen at 00:00:40.
        Yii::$app->db->createCommand()->update('user_http_session', ['expire' => $midnight + 30 + self::TIMEOUT])->execute();
        $this->assertNull($sampler->sampleIfDue($midnight + 40), 'no sample: the interval has not passed');

        // Both days, though no sample was taken in between: the session
        // never had to survive until the next sample.
        $this->assertSame([[date('Y-m-d', $midnight - 86400), 1], [date('Y-m-d', $midnight), 1]], $this->activeDays());
        $this->assertSame(1, (int)Sample::find()->count());
    }

    public function testTwoSessionsOfAUserCanGiveTwoDays(): void
    {
        $midnight = strtotime('today 00:00');
        // Phone just before midnight, computer just after; one cron run.
        $this->session(1, $midnight - 30);
        $this->session(1, $midnight + 20);

        (new Sampler($this->module()))->sampleIfDue($midnight + 40);

        $this->assertSame([[date('Y-m-d', $midnight - 86400), 1], [date('Y-m-d', $midnight), 1]], $this->activeDays());
    }

    public function testALongerSessionTimeoutIsTakenFromTheSessions(): void
    {
        $now = strtotime('today 12:00');
        Yii::$app->db->createCommand()->insert('user_http_session', [
            'id' => 'test-long', 'expire' => $now + 14400, 'user_id' => 1, 'data' => '',
        ])->execute();

        (new Sampler($this->module()))->sample($now);

        $this->assertSame(14400, $this->module()->getSessionTimeout());
    }

    /**
     * @return array<int, array{0: string, 1: int}>
     */
    private function activeDays(): array
    {
        $rows = ActiveDay::find()->select(['day', 'user_id'])->orderBy(['user_id' => SORT_ASC, 'day' => SORT_ASC])->asArray()->all();

        return array_map(static fn(array $row) => [$row['day'], (int)$row['user_id']], $rows);
    }

    public function testSampleIfDueFollowsTheInterval(): void
    {
        $this->module()->settings->set('sampleInterval', 10);
        $sampler = new Sampler($this->module());
        $now = time();

        $this->assertNotNull($sampler->sampleIfDue($now));
        $this->assertNull($sampler->sampleIfDue($now + 5 * 60));
        // A cron run a few seconds early still takes the sample.
        $this->assertNotNull($sampler->sampleIfDue($now + 10 * 60 - 20));
        $this->assertSame(2, (int)Sample::find()->count());
    }

    public function testNoSessionsGiveZeros(): void
    {
        $sample = (new Sampler($this->module()))->sample();

        $this->assertSame([0, 0, 0, 0], [$sample->sessions, $sample->users, $sample->active_users, $sample->guests]);
    }
}
