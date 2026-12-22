<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\communityInsights\models\DailyValue;
use humhub\modules\communityInsights\services\Metrics;
use humhub\modules\communityInsights\services\Report;
use Yii;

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

    public function testTheRetentionTriangleReadsTheEndOfEachMonth(): void
    {
        // Everybody registered in October 2026: one cohort.
        Yii::$app->db->createCommand()->update('user', ['created_at' => '2026-10-15 10:00:00'])->execute();
        // +0: the last day of October.
        $this->value('2026-10-31', Metrics::COHORT_ACTIVE, 80, '2026-10');
        // +1: November 30 missing (the cron jobs did not run), the 27th is in the last week.
        $this->value('2026-11-27', Metrics::COHORT_ACTIVE, 60, '2026-10');
        // Not the end of a month: never read.
        $this->value('2026-11-10', Metrics::COHORT_ACTIVE, 99, '2026-10');

        $tab = (new Report('30d', $this->module(), strtotime('2026-12-10 12:00:00')))->tab(Report::TAB_ENGAGEMENT);
        $triangle = null;
        foreach ($tab['tables'] as $table) {
            if ($table['id'] === 'cohorts-triangle') {
                $triangle = $table;
            }
        }

        $this->assertNotNull($triangle);
        $this->assertSame(['2026-10', 80, 60, null], array_slice($triangle['rows'][0], 0, 4));
        $this->assertSame('+0', $triangle['columns'][1]);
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

    public function testFirstDayOfAnUpgradeIsTheOldestMeasuredDay(): void
    {
        // A module enabled before the setting existed has measured rows
        // already: their oldest day is the true start of the recording,
        // not the day of the first daily run after the update.
        \humhub\modules\communityInsights\services\DailyStore::put('2026-03-14', [Metrics::USERS_TOTAL => ['' => 10]]);
        $this->module()->settings->set('firstDay', null);

        $this->module()->startRecording();

        $this->assertSame('2026-03-14', $this->module()->settings->getUncached('firstDay'));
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

    public function testStickinessIsOfTheLastCompleteDayInEveryPeriod(): void
    {
        // A Monday: the week and today have no value yet.
        $now = strtotime('2026-12-07 12:00:00');
        $this->value('2026-12-05', Metrics::ACTIVE_DAY, 20);
        $this->value('2026-12-05', Metrics::ACTIVE_MONTH, 40);
        $this->value('2026-12-06', Metrics::ACTIVE_DAY, 10);
        $this->value('2026-12-06', Metrics::ACTIVE_MONTH, 40);

        foreach (['30d', '90d', '1y', 'all'] as $range) {
            $tab = (new Report($range, $this->module(), $now))->tab(Report::TAB_USERS);
            $this->assertSame(25, $tab['kpis'][4]['value'], $range);
        }

        // Recorded too long ago: no figure instead of an old one.
        $tab = (new Report('30d', $this->module(), strtotime('2027-02-01 12:00:00')))->tab(Report::TAB_USERS);
        $this->assertNull($tab['kpis'][4]['value']);
    }

    public function testTheChangeOfATotalIsWhatWasAddedInThePeriod(): void
    {
        // Two users a day, rebuilt from the first day of the platform.
        $now = strtotime('2026-12-02 12:00:00');
        $total = 0;
        $values = [];
        for ($day = '2024-09-11'; $day < '2026-12-02'; $day = date('Y-m-d', strtotime($day . ' +1 day'))) {
            $total += 2;
            $values[$day] = [Metrics::USERS_NEW => ['' => 2], Metrics::USERS_TOTAL => ['' => $total]];
        }
        \humhub\modules\communityInsights\services\DailyStore::addMissing($values);

        foreach (['30d', '90d', '1y', 'all'] as $range) {
            $kpis = (new Report($range, $this->module(), $now))->tab(Report::TAB_USERS)['kpis'];
            // The same as the new users of the period, first day included.
            $this->assertStringStartsWith('+' . Yii::$app->formatter->asInteger($kpis[1]['value']) . ' in the period', $kpis[0]['hint'], $range);
            if ($range === 'all') {
                $this->assertSame($total, $kpis[1]['value']);
            }
        }
        // The period before has as many days, all complete.
        $hint = (new Report('30d', $this->module(), $now))->tab(Report::TAB_USERS)['kpis'][0]['hint'];
        $this->assertSame('+58 in the period (+60 in the previous one)', $hint);
    }

    public function testTheChangeOfATotalFirstMeasuredInThePeriodStartsFromIt(): void
    {
        // What was there before the first measure is unknown: not "new".
        $this->value('2026-11-20', Metrics::USERS_TOTAL, 100);
        $this->value('2026-12-01', Metrics::USERS_TOTAL, 103);

        $kpi = (new Report('30d', $this->module(), strtotime('2026-12-02 12:00:00')))->tab(Report::TAB_USERS)['kpis'][0];

        $this->assertSame('+3 in the period', $kpi['hint']);
    }

    public function testEveryTabAndExportOfACustomPeriod(): void
    {
        foreach (['2020-01-01_2020-01-01', '2025-01-01_2025-12-31', '2010-01-01_2099-01-01'] as $range) {
            $report = new Report($range, $this->module());
            foreach (Report::TABS as $tab) {
                $data = $report->tab($tab);
                $this->assertNotSame([], $data['periodNotes'], $range);
                foreach ($data['charts'] as $chart) {
                    foreach ($chart['series'] as $series) {
                        $this->assertCount(count($chart['labels']), $series['values'], $range . ' ' . $chart['id']);
                    }
                }
            }
            $file = (new \humhub\modules\communityInsights\services\Exporter($this->module()))->export('all', $range, 'xlsx');
            $this->assertStringContainsString($report->series->range, $file['name']);
            unlink($file['path']);
        }
    }

    public function testRecordedFiguresHaveTheirCharts(): void
    {
        $day = self::day(-1);
        $this->module()->settings->set('devicesSince', $day);
        $this->value($day, Metrics::ONLINE_GUESTS_MAX, 7);
        $this->value($day, Metrics::COMMENTS_TOTAL, 50);
        $this->value($day, Metrics::LIKES_TOTAL, 60);
        // More browsers than series: the smallest and the unknown go together.
        foreach (['chrome' => 9, 'edge' => 8, 'firefox' => 7, 'safari' => 6, 'samsung' => 5, 'opera' => 4, 'app' => 3, 'other' => 20] as $browser => $n) {
            $this->value($day, Metrics::DEVICES_BROWSER, $n, $browser);
        }
        $this->value($day, Metrics::DEVICES_OS, 5, 'windows');
        $this->value($day, Metrics::USERS_LANGUAGE, 3, 'it');
        $this->value($day, Metrics::USERS_TIMEZONE, 3, 'Europe/Rome');

        $report = new Report('30d', $this->module());
        $charts = [];
        foreach ([Report::TAB_ONLINE, Report::TAB_CONTENT, Report::TAB_USERS] as $tab) {
            $charts += array_column($report->tab($tab)['charts'], null, 'id');
        }
        $value = static fn(string $id) => array_map(static fn(array $one) => $one['values'][28], array_column($charts[$id]['series'], null, 'key'));
        $this->assertSame([Metrics::ONLINE_GUESTS_MAX => 7], $value('online-guests'));
        $this->assertSame([Metrics::COMMENTS_TOTAL => 50, Metrics::LIKES_TOTAL => 60], $value('interactions-total'));
        $this->assertSame(['chrome' => 9, 'edge' => 8, 'firefox' => 7, 'safari' => 6, 'samsung' => 5, 'opera' => 4, 'other' => 23], $value('devices-browser'));
        $this->assertSame(['windows' => 5], $value('devices-os'));
        $this->assertSame(['it' => 3], $value('users-language'));
        $this->assertSame(['Europe/Rome' => 3], $value('users-timezone'));
    }

}
