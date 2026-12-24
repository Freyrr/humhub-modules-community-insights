<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\communityInsights\models\DailyValue;
use humhub\modules\communityInsights\services\Metrics;
use humhub\modules\communityInsights\services\Series;

/**
 * Reading the daily values per day, week and month.
 */
class SeriesTest extends InsightsTestCase
{
    /** A Wednesday. */
    private static function now(): int
    {
        return strtotime('2026-12-02 12:00:00');
    }

    public function testDailyBucketsOfTheLast30Days(): void
    {
        $series = new Series(Series::RANGE_30D, self::now());

        $this->assertCount(30, $series->buckets());
        $this->assertSame('2026-11-03', $series->keys()[0]);
        $this->assertSame('2026-12-02', $series->keys()[29]);
        $this->assertSame('2026-12-01', $series->lastComplete);
    }

    public function testYesterdayIsAGapUntilTheDailyRunHasCountedIt(): void
    {
        $settings = $this->module()->settings;
        $settings->set('firstDay', '2026-10-01');
        $settings->set('lastCompletedDay', '2026-11-30');
        $this->value('2026-11-30', Metrics::USERS_NEW, 3);
        $this->value('2026-11-30', Metrics::USERS_TOTAL, 10);

        $series = new Series(Series::RANGE_30D, self::now());
        $this->assertSame(['2026-11-30', '2026-12-01'], [$series->lastComplete, $series->lastEnded]);
        // Not 0: not known yet.
        $this->assertSame([3, null, null], array_slice($series->sum(Metrics::USERS_NEW)['values'], -3));
        $this->assertSame(3, $series->total(Metrics::USERS_NEW));
        $this->assertStringContainsString('Nov 30, 2026', (string)$series->pendingNote());

        // After the run a day without new users is 0.
        $settings->set('lastCompletedDay', '2026-12-01');
        $series = new Series(Series::RANGE_30D, self::now());
        $this->assertSame([3, 0, null], array_slice($series->sum(Metrics::USERS_NEW)['values'], -3));
        $this->assertNull($series->pendingNote());

        // A period of the past does not wait for anything.
        $settings->set('lastCompletedDay', '2026-11-30');
        $past = new Series('2026-11-01_2026-11-20', self::now());
        $this->assertSame(['2026-11-20', null], [$past->lastComplete, $past->pendingNote()]);

        // Installed yesterday, no daily run yet: only the history is known.
        $settings->delete('lastCompletedDay');
        $settings->set('firstDay', '2026-12-01');
        $this->assertSame('2026-11-30', (new Series(Series::RANGE_30D, self::now()))->lastComplete);
    }

    public function testTheFlowsAgainstTheSameNumberOfDaysBefore(): void
    {
        for ($day = '2026-09-01'; $day <= '2026-12-01'; $day = date('Y-m-d', strtotime($day . ' +1 day'))) {
            $this->value($day, Metrics::LIKES_NEW, $day < '2026-11-03' ? 2 : 1);
        }
        $series = new Series(Series::RANGE_30D, self::now());
        // 29 complete days, and the 29 before them.
        $this->assertSame([29, 58], [$series->total(Metrics::LIKES_NEW), $series->totalBefore(Metrics::LIKES_NEW)]);
        $this->assertSame(['2026-10-05', '2026-11-02'], $series->daysBefore($series->lastComplete));
        // Not enough days before, no period before, never recorded.
        $this->assertNull((new Series(Series::RANGE_90D, self::now()))->totalBefore(Metrics::LIKES_NEW));
        $this->assertNull((new Series(Series::RANGE_ALL, self::now()))->totalBefore(Metrics::LIKES_NEW));
        $this->assertNull($series->totalBefore(Metrics::COMMENTS_NEW));
        // Before the first day of a rebuilt history nothing existed: 0, and not unknown.
        $this->value('2026-10-20', Metrics::COMMENTS_NEW, 4, '', DailyValue::SOURCE_REBUILT);
        $this->value('2026-11-10', Metrics::COMMENTS_NEW, 7);
        $this->assertSame(4, (new Series(Series::RANGE_30D, self::now()))->totalBefore(Metrics::COMMENTS_NEW));
    }

    public function testWeeksStartOnMondayAndMonthsOnTheFirst(): void
    {
        $weeks = (new Series(Series::RANGE_1Y, self::now()))->buckets();
        $this->assertSame('Monday', date('l', strtotime($weeks[0]['start'])));
        $this->assertSame('2026-11-30', end($weeks)['start']);
        $this->assertSame('2026-12-02', end($weeks)['end']);

        $this->value('2025-02-14', Metrics::USERS_TOTAL, 1);
        $months = (new Series(Series::RANGE_ALL, self::now()))->buckets();
        $this->assertSame(['start' => '2025-02-01', 'end' => '2025-02-28'], $months[0]);
        $this->assertSame(['start' => '2026-12-01', 'end' => '2026-12-02'], end($months));
    }

    public function testTotalsAreCarriedForward(): void
    {
        $this->value('2026-10-01', Metrics::USERS_TOTAL, 10, '', DailyValue::SOURCE_REBUILT);
        $this->value('2026-11-10', Metrics::USERS_TOTAL, 12);
        $this->value('2026-11-20', Metrics::USERS_TOTAL, 15);

        $result = (new Series(Series::RANGE_30D, self::now()))->sum(Metrics::USERS_TOTAL);

        // 2026-11-03 .. 2026-11-09: the value of 2026-10-01, rebuilt.
        $this->assertSame(10, $result['values'][0]);
        $this->assertTrue($result['rebuilt'][0]);
        $this->assertSame(12, $result['values'][7]);
        $this->assertFalse($result['rebuilt'][7]);
        $this->assertSame(15, $result['values'][29]);
    }

    public function testTotalsStartFromTheLastMeasuredDayBeforeThePeriod(): void
    {
        $this->value('2020-01-01', Metrics::CONTENT_TOTAL, 9, 'app\Old');
        $this->value('2026-10-20', Metrics::CONTENT_TOTAL, 3, 'app\A');
        $this->value('2026-10-25', Metrics::CONTENT_TOTAL, 4, 'app\A', DailyValue::SOURCE_REBUILT);

        $result = (new Series(Series::RANGE_30D, self::now()))->get(Metrics::CONTENT_TOTAL);

        // The rebuilt value after the measured day is applied on top of it;
        // a type gone before that day is not read at all.
        $this->assertSame(4, $result['app\A']['values'][0]);
        $this->assertTrue($result['app\A']['rebuilt'][0]);
        $this->assertArrayNotHasKey('app\Old', $result);
    }

    public function testAMeasuredDaySetsMissingDimensionsToZero(): void
    {
        $this->value('2026-11-10', Metrics::CONTENT_TOTAL, 4, 'app\A');
        $this->value('2026-11-10', Metrics::CONTENT_TOTAL, 6, 'app\B');
        // The last B was deleted: the next measured day has no row for it.
        $this->value('2026-11-20', Metrics::CONTENT_TOTAL, 5, 'app\A');

        $result = (new Series(Series::RANGE_30D, self::now()))->get(Metrics::CONTENT_TOTAL);

        $this->assertSame(6, $result['app\B']['values'][10]);
        $this->assertSame(0, $result['app\B']['values'][29]);
        $this->assertSame(5, $result['app\A']['values'][29]);
    }

    public function testFlowsAreSummedAndEndWithTheLastCompleteDay(): void
    {
        $this->value('2026-11-05', Metrics::USERS_NEW, 2);
        $this->value('2026-11-30', Metrics::USERS_NEW, 3);
        $this->value('2026-12-01', Metrics::USERS_NEW, 4);

        $daily = (new Series(Series::RANGE_30D, self::now()))->sum(Metrics::USERS_NEW)['values'];
        // Before the first value: no data; days without anything: 0; today: not complete.
        $this->assertNull($daily[0]);
        $this->assertSame(2, $daily[2]);
        $this->assertSame(0, $daily[3]);
        $this->assertSame(4, $daily[28]);
        $this->assertNull($daily[29]);

        $weekly = new Series(Series::RANGE_1Y, self::now());
        $values = $weekly->sum(Metrics::USERS_NEW)['values'];
        // The week of 2026-11-30 so far: 3 + 4.
        $this->assertSame(7, end($values));
        $this->assertSame(9, $weekly->total(Metrics::USERS_NEW));
    }

    public function testPeaksAndAverages(): void
    {
        $this->value('2026-11-30', Metrics::ONLINE_MAX, 8);
        $this->value('2026-12-01', Metrics::ONLINE_MAX, 5);
        $this->value('2026-11-30', Metrics::ONLINE_AVG, 4);
        $this->value('2026-12-01', Metrics::ONLINE_AVG, 1);

        $weekly = new Series(Series::RANGE_1Y, self::now());
        $max = $weekly->sum(Metrics::ONLINE_MAX)['values'];
        $avg = $weekly->sum(Metrics::ONLINE_AVG)['values'];

        $this->assertSame(8, end($max));
        $this->assertSame(3, end($avg));
        // A week without samples has no value.
        $this->assertNull($max[0]);
    }

    public function testUnknownRangeFallsBackTo30Days(): void
    {
        $this->assertSame(Series::RANGE_30D, (new Series('forever', self::now()))->range);
    }

    public function testTheLast12MonthsStartWithAWholeWeek(): void
    {
        // Opened on a Sunday: 364 days before is a Sunday too.
        $series = new Series(Series::RANGE_1Y, strtotime('2026-12-06 12:00:00'));
        $this->assertSame('2025-12-01', $series->from);
        $this->assertSame($series->from, $series->buckets()[0]['start']);

        $this->value('2025-12-01', Metrics::USERS_NEW, 3);
        $this->value('2025-12-07', Metrics::USERS_NEW, 1);
        $this->assertSame(4, $series->sum(Metrics::USERS_NEW)['values'][0]);
    }

    public function testATotalAtTheEndOfADay(): void
    {
        $series = new Series(Series::RANGE_30D, self::now());
        $this->assertNull($series->totalAt(Metrics::CONTENT_TOTAL, '2026-11-02'));

        // Rebuilt from the first day: nothing existed before.
        $this->value('2026-10-01', Metrics::CONTENT_TOTAL, 10, 'a', DailyValue::SOURCE_REBUILT);
        $this->value('2026-10-05', Metrics::CONTENT_TOTAL, 4, 'b', DailyValue::SOURCE_REBUILT);
        $this->assertSame(0, $series->totalAt(Metrics::CONTENT_TOTAL, '2026-09-30'));
        $this->assertSame(10, $series->totalAt(Metrics::CONTENT_TOTAL, '2026-10-04'));
        $this->assertSame(14, $series->totalAt(Metrics::CONTENT_TOTAL, '2026-10-20'));

        // A measured day is complete: "b" is gone.
        $this->value('2026-10-21', Metrics::CONTENT_TOTAL, 11, 'a');
        $this->assertSame(11, $series->totalAt(Metrics::CONTENT_TOTAL, '2026-10-25'));
    }

    public function testTheDatesOfACustomPeriod(): void
    {
        $now = strtotime('2026-02-20 12:00:00');
        $this->assertSame(['2026-01-05', '2026-01-20'], Series::dates('2026-01-05_2026-01-20', $now));
        // The other way round, beyond today, before HumHub.
        $this->assertSame(['2026-01-05', '2026-01-20'], Series::dates('2026-01-20_2026-01-05', $now));
        $this->assertSame(['2026-02-01', '2026-02-20'], Series::dates('2026-02-01_2027-01-01', $now));
        $this->assertSame([Series::FIRST_DATE, '2026-02-20'], Series::dates('0001-01-01_9999-12-31', $now));
        foreach (['30d', '', '_', '2026-02-30_2026-03-01', '2026-01-05', '2026-01-05_', '2026-03-01_2026-04-01', '2001-01-01_2002-01-01',
            "2026-01-05_2026-01-20\n", '2026-1-5_2026-1-20', "2026-01-05_2026-01-20' OR 1=1"] as $wrong) {
            $this->assertNull(Series::dates($wrong, $now), $wrong);
            $this->assertSame('30d', (new Series($wrong, $now))->range);
        }
        $this->assertSame('90d', Series::requested('90d', '', ''));
        $this->assertSame('2026-01-05_2026-01-20', Series::requested('90d', '2026-01-05', '2026-01-20'));
        $this->assertFalse(Series::isValid(Series::requested('90d', '2026-01-05', '')));
    }

    public function testTheStepAndTheDaysOfACustomPeriod(): void
    {
        $now = strtotime('2026-02-20 12:00:00');
        // Days, in the past: complete until its last day.
        $series = new Series('2026-01-05_2026-01-20', $now);
        $this->assertSame([Series::STEP_DAY, 16, '2026-01-20', -1], [$series->step, count($series->buckets()), $series->lastComplete, $series->incomplete()]);
        $this->assertSame(16, $series->days());
        // Until today: today is not complete.
        $this->assertSame('2026-02-19', (new Series('2026-02-20_2026-02-20', $now))->lastComplete);
        $this->assertCount(1, (new Series('2026-02-20_2026-02-20', $now))->buckets());

        // Weeks, cut on the days chosen: a Wednesday and a Thursday.
        $series = new Series('2025-10-01_2026-01-15', $now);
        $buckets = $series->buckets();
        $this->assertSame(Series::STEP_WEEK, $series->step);
        $this->assertSame([['start' => '2025-10-01', 'end' => '2025-10-05'], ['start' => '2025-10-06', 'end' => '2025-10-12']], array_slice($buckets, 0, 2));
        $this->assertSame(['start' => '2026-01-12', 'end' => '2026-01-15'], end($buckets));
        $this->assertSame(-1, $series->incomplete());
        $this->assertCount(2, $series->notes());
        // Until today the last week is still growing.
        $series = new Series('2025-10-01_2026-02-20', $now);
        $this->assertSame(count($series->buckets()) - 1, $series->incomplete());

        // Months.
        $buckets = (new Series('2020-03-10_2025-06-20', $now))->buckets();
        $this->assertSame([['start' => '2020-03-10', 'end' => '2020-03-31'], ['start' => '2025-06-01', 'end' => '2025-06-20']], [$buckets[0], end($buckets)]);
        $this->assertSame([], (new Series('1y', $now))->notes());
    }

    public function testACustomPeriodReadsOnlyItsDays(): void
    {
        $now = strtotime('2026-02-20 12:00:00');
        foreach (['2026-01-04' => 1, '2026-01-05' => 2, '2026-01-20' => 4, '2026-01-21' => 8] as $day => $n) {
            $this->value($day, Metrics::USERS_NEW, $n);
            $this->value($day, Metrics::USERS_TOTAL, $n * 100);
        }
        $series = new Series('2026-01-05_2026-01-20', $now);
        $this->assertSame(6, $series->total(Metrics::USERS_NEW));
        $this->assertSame(400, $series->latest(Metrics::USERS_TOTAL));
        $this->assertSame(100, $series->totalAt(Metrics::USERS_TOTAL, '2026-01-04'));
    }

    public function testQuietDaysOfAFlowAreZerosWhenItWasRecordedBefore(): void
    {
        $now = strtotime('2026-02-20 12:00:00');
        $this->value('2025-06-10', Metrics::USERS_NEW, 5);
        $this->value('2026-02-10', Metrics::USERS_NEW, 2);
        $values = (new Series('30d', $now))->sum(Metrics::USERS_NEW)['values'];
        // From the first day of the period, not from the first new user in it; today is not complete.
        $this->assertSame(array_merge(array_fill(0, 19, 0), [2], array_fill(0, 9, 0), [null]), $values);
        // A period with nothing at all, one across the first day, one before it.
        $this->assertSame([0, 0, 0], (new Series('2025-08-01_2025-08-03', $now))->sum(Metrics::USERS_NEW)['values']);
        $this->assertSame([null, 5, 0], (new Series('2025-06-09_2025-06-11', $now))->sum(Metrics::USERS_NEW)['values']);
        $this->assertSame([null, null], (new Series('2025-01-01_2025-01-02', $now))->sum(Metrics::USERS_NEW)['values']);
        // Never recorded: unknown, not zero.
        $this->assertSame([null, null], (new Series('2025-08-01_2025-08-02', $now))->sum(Metrics::MESSAGES_NEW)['values']);
    }

    public function testActiveUsersAreNotCarriedOverDaysNotRecorded(): void
    {
        $now = strtotime('2026-02-20 12:00:00');
        foreach (['2026-02-01', '2026-02-02', '2026-02-15', '2026-02-19'] as $day) {
            $this->value($day, Metrics::ACTIVE_MONTH, 9);
            $this->value($day, Metrics::USERS_TOTAL, 30);
        }
        $series = new Series('2026-02-01_2026-02-20', $now);
        $values = array_combine($series->keys(), $series->sum(Metrics::ACTIVE_MONTH)['values']);
        $this->assertSame([9, 9, null, null, 9], [$values['2026-02-02'], $values['2026-02-04'], $values['2026-02-05'], $values['2026-02-14'], $values['2026-02-15']]);
        // Today shows yesterday; the state of the platform is always carried.
        $this->assertSame(9, $series->latest(Metrics::ACTIVE_MONTH));
        $this->assertNotContains(null, $series->sum(Metrics::USERS_TOTAL)['values']);
        // A week has the last value of its days.
        $week = new Series('1y', $now);
        $values = array_combine($week->keys(), $week->sum(Metrics::ACTIVE_MONTH)['values']);
        $this->assertSame([9, null, 9, 9], [$values['2026-02-02'], $values['2026-01-19'], $values['2026-02-09'], $values['2026-02-16']]);
    }

    public function testAnAverageCountsTheDaysWithZero(): void
    {
        $now = strtotime('2026-02-20 12:00:00');
        // A week with two days recorded: 10 computers on both, 4 tablets on one.
        $this->value('2026-02-03', Metrics::DEVICES_TYPE, 10, 'desktop');
        $this->value('2026-02-04', Metrics::DEVICES_TYPE, 10, 'desktop');
        $this->value('2026-02-04', Metrics::DEVICES_TYPE, 4, 'tablet');
        // Messages: first ever on a Tuesday, then only on Thursday.
        $this->value('2026-01-27', Metrics::MESSAGES_SENDERS, 6);
        $this->value('2026-02-05', Metrics::MESSAGES_SENDERS, 14);
        $year = new Series('1y', $now);
        $week = array_search('2026-02-02', $year->keys(), true);
        $all = $year->get(Metrics::DEVICES_TYPE);
        $this->assertSame([10, 2], [$all['desktop']['values'][$week], $all['tablet']['values'][$week]]);
        // The same when only one device is asked, and nothing else comes back.
        $one = $year->get(Metrics::DEVICES_TYPE, ['tablet']);
        $this->assertSame(['tablet'], array_keys($one));
        $this->assertSame(2, $one['tablet']['values'][$week]);

        // Day by day: no tablet is 0 on a day recorded, unknown on the others.
        $tablet = (new Series('2026-02-02_2026-02-05', $now))->get(Metrics::DEVICES_TYPE)['tablet']['values'];
        $this->assertSame([null, 0, 4, null], $tablet);
        // A device never seen in the period has no values at all: no line of zeros in the chart.
        $this->assertSame([null, null], (new Series('2026-02-03_2026-02-04', $now))->get(Metrics::DEVICES_TYPE, ['other'])['other']['values']);

        $senders = $year->sum(Metrics::MESSAGES_SENDERS)['values'];
        // 6 over 6 days (Tuesday to Sunday), 14 over 7, none, and nothing before the first.
        $this->assertSame([null, 1, 2, 0], [$senders[$week - 2], $senders[$week - 1], $senders[$week], $senders[$week + 1]]);
        $day = new Series('2026-02-04_2026-02-06', $now);
        $this->assertSame([0, 14, 0], $day->sum(Metrics::MESSAGES_SENDERS)['values']);
    }

}
