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
}
