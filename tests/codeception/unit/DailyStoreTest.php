<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\communityInsights\models\DailyValue;
use humhub\modules\communityInsights\services\DailyStore;
use humhub\modules\communityInsights\services\Metrics;
use humhub\modules\communityInsights\services\Series;

/**
 * Writing the daily values.
 */
class DailyStoreTest extends InsightsTestCase
{
    public function testMeasuredValuesReplaceAndRebuiltValuesOnlyFill(): void
    {
        DailyStore::addMissing(['2026-01-01' => [Metrics::USERS_TOTAL => ['' => 5]]]);
        DailyStore::put('2026-01-01', [Metrics::USERS_TOTAL => ['' => 7]]);
        DailyStore::addMissing(['2026-01-01' => [Metrics::USERS_TOTAL => ['' => 9]]]);

        $this->assertSame(7, $this->stored('2026-01-01', Metrics::USERS_TOTAL));
        $this->assertSame(DailyValue::SOURCE_MEASURED, $this->source('2026-01-01', Metrics::USERS_TOTAL));
    }

    public function testLongDimensionsNeverShareARow(): void
    {
        $prefix = 'app\\modules\\' . str_repeat('x', 200);
        DailyStore::put('2026-01-01', [Metrics::CONTENT_TOTAL => [$prefix . '\\A' => 1, $prefix . '\\B' => 2]]);

        $this->assertSame(1, $this->stored('2026-01-01', Metrics::CONTENT_TOTAL, DailyStore::dimension($prefix . '\\A')));
        $this->assertSame(2, $this->stored('2026-01-01', Metrics::CONTENT_TOTAL, DailyStore::dimension($prefix . '\\B')));
        $this->assertSame(190, mb_strlen(DailyStore::dimension($prefix . '\\A')));
        $this->assertSame('app\\A', DailyStore::dimension('app\\A'));
    }

    public function testAMeasuredValueIsNeverReplacedByARebuiltOne(): void
    {
        DailyStore::put('2026-01-01', [Metrics::CONTENT_NEW => ['app\Post' => 7]]);
        DailyStore::put('2026-01-01', [Metrics::CONTENT_NEW => ['app\Post' => 5]], DailyValue::SOURCE_REBUILT);
        $this->assertSame(7, $this->stored('2026-01-01', Metrics::CONTENT_NEW, 'app\Post'));
        $this->assertSame(DailyValue::SOURCE_MEASURED, $this->source('2026-01-01', Metrics::CONTENT_NEW, 'app\Post'));

        // A rebuilt value is replaced by a measured one.
        DailyStore::put('2026-01-02', [Metrics::CONTENT_NEW => ['app\Post' => 5]], DailyValue::SOURCE_REBUILT);
        DailyStore::put('2026-01-02', [Metrics::CONTENT_NEW => ['app\Post' => 6]]);
        $this->assertSame(6, $this->stored('2026-01-02', Metrics::CONTENT_NEW, 'app\Post'));
        $this->assertSame(DailyValue::SOURCE_MEASURED, $this->source('2026-01-02', Metrics::CONTENT_NEW, 'app\Post'));
    }

    public function testTotalsThatDisappearGetAZero(): void
    {
        DailyStore::putTotals('2026-01-01', [Metrics::CONTENT_TOTAL => ['app\Post' => 4]]);
        // All the content deleted: no type at all the next day.
        DailyStore::putTotals('2026-01-02', [Metrics::CONTENT_TOTAL => []]);
        $this->assertSame(0, $this->stored('2026-01-02', Metrics::CONTENT_TOTAL, 'app\Post'));

        // A second run of the same day removes a type gone in between.
        DailyStore::putTotals('2026-01-03', [Metrics::CONTENT_TOTAL => ['app\Wiki' => 1, 'app\Poll' => 2]]);
        DailyStore::putTotals('2026-01-03', [Metrics::CONTENT_TOTAL => ['app\Wiki' => 1]]);
        $this->assertSame(0, $this->stored('2026-01-03', Metrics::CONTENT_TOTAL, 'app\Poll'));

        $series = (new Series(Series::RANGE_30D, strtotime('2026-01-05 12:00')))->sum(Metrics::CONTENT_TOTAL)['values'];
        $this->assertSame([4, 0, 1, 1], array_slice($series, 25, 4));
    }
}
