<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\communityInsights\models\DailyValue;
use humhub\modules\communityInsights\services\Metrics;
use humhub\modules\communityInsights\services\Report;

/**
 * What the tabs show.
 */
class ReportTest extends InsightsTestCase
{
    public function testTheTypesShownAreTheLargestAtTheEndOfThePeriod(): void
    {
        $now = strtotime('2026-12-02 12:00:00');
        // Old: many at the start of the period, none any more.
        $this->value('2026-11-05', Metrics::CONTENT_TOTAL, 50, 'app\Old');
        $this->value('2026-11-05', Metrics::CONTENT_TOTAL, 2, 'app\Current');
        $this->value('2026-11-30', Metrics::CONTENT_TOTAL, 9, 'app\Current');
        $this->module()->maxChartSeries = 1;

        try {
            $tab = (new Report('30d', $this->module(), $now))->tab(Report::TAB_CONTENT);
        } finally {
            $this->module()->maxChartSeries = 6;
        }

        $keys = array_column($tab['charts'][0]['series'], 'key');
        $this->assertSame('app\Current', $keys[0]);
        $this->assertContains('other', $keys);
    }

    public function testRebuiltValuesAreMarkedPointByPoint(): void
    {
        $now = strtotime('2026-12-02 12:00:00');
        // Measured, then a day the daily run missed (rebuilt), then measured.
        $this->value('2026-11-28', Metrics::USERS_NEW, 1);
        $this->value('2026-11-29', Metrics::USERS_NEW, 2, '', DailyValue::SOURCE_REBUILT);
        $this->value('2026-11-30', Metrics::USERS_NEW, 3);

        $chart = $this->chart((new Report('30d', $this->module(), $now))->tab(Report::TAB_USERS), 'users-new');

        $rebuilt = $chart['series'][0]['rebuilt'];
        $this->assertSame([false, true, false], array_slice($rebuilt, 25, 3));
        // Days: nothing in progress (today is not shown).
        $this->assertSame(-1, $chart['incomplete']);
    }

    public function testTheWeekNotEndedIsInProgressForFlowsOnly(): void
    {
        $report = (new Report('1y', $this->module(), strtotime('2026-12-02 12:00:00')))->tab(Report::TAB_USERS);

        $new = $this->chart($report, 'users-new');
        $this->assertSame(count($new['labels']) - 1, $new['incomplete']);
        // A total is the state of its last day: complete.
        $this->assertSame(-1, $this->chart($report, 'users-total')['incomplete']);
    }

    public function testAuthorsAmongTheActiveNeverPass100Percent(): void
    {
        $now = strtotime('2026-12-02 12:00:00');
        // 50 authors, 40 active users: some write without a web session.
        $this->value('2026-12-01', Metrics::AUTHORS_MONTH, 50);
        $this->value('2026-12-01', Metrics::ACTIVE_MONTH, 40);

        $tab = (new Report('30d', $this->module(), $now))->tab(Report::TAB_ENGAGEMENT);

        $this->assertSame(100, $tab['kpis'][1]['value']);
        $this->assertSame('percent', $tab['kpis'][1]['unit']);
    }

    public function testFirstDayIsReadWithoutBeingStored(): void
    {
        $this->assertSame(date('Y-m-d'), $this->module()->getFirstDay());
        $this->assertNull($this->module()->settings->getUncached('firstDay'));

        $this->module()->startRecording();
        $this->module()->settings->set('firstDay', '2026-01-01');
        $this->module()->startRecording();
        $this->assertSame('2026-01-01', $this->module()->getFirstDay());
    }

    private function chart(array $tab, string $id): array
    {
        foreach ($tab['charts'] as $chart) {
            if ($chart['id'] === $id) {
                return $chart;
            }
        }
        $this->fail('No chart ' . $id);
    }
}
