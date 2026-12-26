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
    public function testTheMonthlyActiveUsersAreTheLastKnownOnesWithTheirDay(): void
    {
        $now = strtotime('2026-03-20 12:00:00');
        $this->module()->settings->set('firstDay', '2026-01-01');
        $this->module()->settings->set('lastCompletedDay', '2026-03-19');
        $read = fn(string $tab, string $label, string $range = '30d'): array
            => array_column((new Report($range, $this->module(), $now))->tab($tab)['kpis'], null, 'label')[$label];
        $month = Metrics::label(Metrics::ACTIVE_MONTH);
        $this->assertNull($read(Report::TAB_OVERVIEW, $month)['value'], 'Nothing recorded');

        $this->value('2026-03-15', Metrics::ACTIVE_MONTH, 40);
        foreach (['30d', '1y', 'all'] as $range) {
            $kpi = $read(Report::TAB_OVERVIEW, $month, $range);
            $this->assertSame(40, $kpi['value'], $range);
            $this->assertStringContainsString('Mar 15, 2026', (string)$kpi['hint'], $range);
        }
        $share = $read(Report::TAB_ENGAGEMENT, 'Writers among the active');
        $this->assertIsInt($share['value']);
        $this->assertStringContainsString('Mar 15, 2026', $share['hint']);

        // The last day has them: no date.
        $this->value('2026-03-19', Metrics::ACTIVE_MONTH, 45);
        $this->assertSame([45, null], array_values(array_intersect_key($read(Report::TAB_OVERVIEW, $month), ['value' => 1, 'hint' => 1])));
        $this->assertStringNotContainsString('Mar', $read(Report::TAB_ENGAGEMENT, 'Writers among the active')['hint']);

        // Too old for a share with who writes now, but still the last known.
        DailyValue::deleteAll();
        $this->value('2026-03-05', Metrics::ACTIVE_MONTH, 40);
        $this->assertSame(40, $read(Report::TAB_OVERVIEW, $month)['value']);
        $this->assertNull($read(Report::TAB_ENGAGEMENT, 'Writers among the active')['value']);
    }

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

    public function testWritersAmongTheActiveNeverPass100Percent(): void
    {
        $now = strtotime('2026-12-02 12:00:00');
        // 7 writers, 6 active users: some write without a web session.
        for ($user = 1; $user <= 7; $user++) {
            Yii::$app->db->createCommand()->insert('comment', ['content_id' => 1, 'message' => 'x', 'created_at' => '2026-12-01 10:00:00', 'created_by' => $user])->execute();
        }
        $this->value('2026-12-01', Metrics::ACTIVE_MONTH, 6);

        $tab = (new Report('30d', $this->module(), $now))->tab(Report::TAB_ENGAGEMENT);

        $this->assertSame([7, 100], array_column(array_slice($tab['kpis'], 0, 2), 'value'));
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

    public function testStickinessIsTheAverageOfTheDaysInEveryPeriod(): void
    {
        // A Monday: the week and today have no value yet.
        $now = strtotime('2026-12-07 12:00:00');
        $this->value('2026-12-05', Metrics::ACTIVE_DAY, 20);
        $this->value('2026-12-05', Metrics::ACTIVE_MONTH, 40);
        $this->value('2026-12-06', Metrics::ACTIVE_DAY, 10);
        $this->value('2026-12-06', Metrics::ACTIVE_MONTH, 40);

        foreach (['30d', '90d', '1y', 'all'] as $range) {
            $tab = (new Report($range, $this->module(), $now))->tab(Report::TAB_USERS);
            // 15 a day out of 40: not the Sunday alone (25).
            $this->assertSame(38, array_column($tab['kpis'], 'value', 'label')['Stickiness'], $range);
        }

        // Recorded too long ago: no figure instead of an old one.
        $tab = (new Report('30d', $this->module(), strtotime('2027-02-01 12:00:00')))->tab(Report::TAB_USERS);
        $this->assertNull(array_column($tab['kpis'], 'value', 'label')['Stickiness']);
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
        // Against as many days: 29 complete ones, and the 29 before them.
        $hint = (new Report('30d', $this->module(), $now))->tab(Report::TAB_USERS)['kpis'][0]['hint'];
        $this->assertSame('+58 in the period (+58 in the previous one)', $hint);

        // Today counts in the total, not in the change nor in the new users.
        $this->value('2026-12-02', Metrics::USERS_TOTAL, $total + 5);
        foreach (['30d' => '+58', '90d' => '+178', '2026-11-30_2026-12-02' => '+4'] as $range => $change) {
            $kpis = (new Report($range, $this->module(), $now))->tab(Report::TAB_USERS)['kpis'];
            $this->assertSame([$total + 5, (int)$change], [$kpis[0]['value'], $kpis[1]['value']], $range);
            $this->assertStringStartsWith($change . ' in the period', $kpis[0]['hint'], $range);
        }
        // A period of today only has no complete day: no change to tell.
        $this->assertNull((new Report('2026-12-02_2026-12-02', $this->module(), $now))->tab(Report::TAB_USERS)['kpis'][0]['hint']);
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

    public function testAPeriodOfTodayOnlyIsNotCountedYet(): void
    {
        $today = date('Y-m-d');
        $day = date('Y-m-d', strtotime('-1 day'));
        \humhub\modules\communityInsights\services\DailyStore::put($day, [Metrics::USERS_NEW => ['' => 2], Metrics::USERS_TOTAL => ['' => 5]]);
        \Yii::$app->getModule('community-insights')->settings->set('firstDay', $day);
        $this->module()->settings->set('lastCompletedDay', $day);

        $data = (new Report($today . '_' . $today))->tab(Report::TAB_USERS);
        $kpis = array_column($data['kpis'], null, 'label');
        $this->assertNull($kpis['New users']['value']);
        $this->assertSame(5, $kpis['Users']['value']);
        $this->assertStringStartsWith('A day is counted by the first daily run', $data['noData']);
        $this->assertContains($data['noData'], $data['periodNotes']);

        // Yesterday has ended, and a past period without data says so.
        $this->assertSame(2, array_column((new Report($day . '_' . $day))->tab(Report::TAB_USERS)['kpis'], 'value', 'label')['New users']);
        $this->assertSame('No data for this period.', (new Report('2010-01-01_2010-02-01'))->tab(Report::TAB_USERS)['noData']);
        // The other periods, and a module that recorded nothing: the cron jobs.
        $this->assertNull((new Report('30d'))->tab(Report::TAB_USERS)['noData']);
        \Yii::$app->getModule('community-insights')->settings->delete('firstDay');
        $this->assertNull((new Report('2010-01-01_2010-02-01'))->tab(Report::TAB_USERS)['noData']);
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

    public function testTheFirstMonthOfRecordingIsNotAGrowth(): void
    {
        // The same 8 users every day, recorded since 40 days: the stored
        // monthly count grows only because its days do.
        $first = self::day(-40);
        $this->module()->settings->set('firstDay', $first);
        for ($i = 0; $i < 40; $i++) {
            $day = self::day(-40 + $i);
            $this->value($day, Metrics::ACTIVE_DAY, 4);
            $this->value($day, Metrics::ACTIVE_WEEK, min(6, 4 + $i));
            $this->value($day, Metrics::ACTIVE_MONTH, min(8, 4 + intdiv($i, 7)));
            $this->value($day, Metrics::COHORT_ACTIVE, min(80, 10 + $i), '2026-01');
            $this->value($day, Metrics::USERS_REACTIVATED, $i < 30 ? 0 : 1);
        }
        $series = (new Report('90d', $this->module()))->series;
        $from = fn(string $metric) => array_search(true, array_map('is_int', array_combine($series->keys(), $series->sum($metric)['values'])), true);
        $this->assertSame($first, $from(Metrics::ACTIVE_DAY));
        $this->assertSame(self::day(-34), $from(Metrics::ACTIVE_WEEK));
        $this->assertSame(self::day(-11), $from(Metrics::ACTIVE_MONTH));
        $this->assertSame(self::day(-11), $from(Metrics::COHORT_ACTIVE));
        $this->assertSame(self::day(-10), $from(Metrics::USERS_REACTIVATED));
        $this->assertSame(10, $series->total(Metrics::USERS_REACTIVATED));

        // After 40 days there is a stickiness; after 20 there is none, and why.
        $kpis = array_column((new Report('30d', $this->module()))->tab(Report::TAB_USERS)['kpis'], null, 'label');
        $this->assertSame(50, $kpis['Stickiness']['value']);
        $this->module()->settings->set('firstDay', self::day(-20));
        $report = new Report('30d', $this->module());
        $kpis = array_column($report->tab(Report::TAB_USERS)['kpis'], null, 'label') + array_column($report->tab(Report::TAB_OVERVIEW)['kpis'], null, 'label');
        foreach (['Stickiness', 'Monthly active users'] as $label) {
            $this->assertNull($kpis[$label]['value'], $label);
            $this->assertStringStartsWith('Data available after 30 days of monitoring (from ' . Yii::$app->formatter->asDate(self::day(10), 'medium'), $kpis[$label]['hint']);
        }
        // The charts and the tables say it too, only where there is no value.
        $charts = array_column($report->tab(Report::TAB_USERS)['charts'], null, 'id');
        $this->assertCount(1, $charts['active-users']['waiting']);
        $this->assertStringStartsWith('Monthly active users: Data available after 30 days', $charts['active-users']['waiting'][0]);
        $engagement = $report->tab(Report::TAB_ENGAGEMENT);
        $charts = array_column($engagement['charts'], null, 'id');
        $this->assertStringStartsWith('Data available after 31 days', $charts['reactivated']['waiting'][0]);
        $this->assertSame([], $charts['authors']['waiting']);
        $kpis = array_column($engagement['kpis'], null, 'label');
        $this->assertNull($kpis['Users back after a month']['value']);
        $this->assertStringStartsWith('Data available after 31 days', $kpis['Users back after a month']['hint']);
        foreach ($engagement['tables'] as $table) {
            $this->assertStringStartsWith('Data available after 30 days', $table['waiting'], $table['id']);
        }

        // With all the days recorded every note is gone.
        $this->module()->settings->set('firstDay', $first);
        $report = new Report('30d', $this->module());
        foreach ([Report::TAB_OVERVIEW, Report::TAB_USERS, Report::TAB_ENGAGEMENT] as $tab) {
            $data = $report->tab($tab);
            $this->assertSame([], array_merge(...array_column($data['charts'], 'waiting')), $tab);
            $this->assertStringNotContainsString('days of monitoring', implode('|', array_column($data['kpis'], 'hint')), $tab);
        }
    }

}
