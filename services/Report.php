<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\communityInsights\models\DailyValue;
use humhub\modules\communityInsights\models\Sample;
use humhub\modules\communityInsights\Module;
use Yii;
use yii\db\Expression;
use yii\db\Query;

/**
 * What each tab of the module page shows, as plain data: key figures,
 * charts and tables. The page renders it, the export writes it to CSV or
 * Excel. Everything comes from the tables of the module, except the users
 * online now (one query on the sessions).
 *
 * A chart: ['id', 'title', 'type' => line|column, 'unit' => count|bytes,
 * 'stacked' => bool, 'labels' => string[], 'keys' => string[],
 * 'series' => [['key', 'label', 'values' => (int|null)[], 'rebuilt' => bool[], 'partial' => bool]],
 *  'incomplete' => index of a period not ended yet or -1, 'note' => ?string].
 */
class Report
{
    public const TAB_OVERVIEW = 'overview';
    public const TAB_USERS = 'users';
    public const TAB_ONLINE = 'online';
    public const TAB_CONTENT = 'content';
    public const TAB_FILES = 'files';
    public const TAB_SPACES = 'spaces';
    public const TAB_ENGAGEMENT = 'engagement';
    public const TAB_INTERACTIONS = 'interactions';
    public const TAB_GROUPS = 'groups';
    public const TABS = [self::TAB_OVERVIEW, self::TAB_ENGAGEMENT, self::TAB_USERS, self::TAB_GROUPS, self::TAB_ONLINE, self::TAB_CONTENT, self::TAB_INTERACTIONS,
        self::TAB_FILES, self::TAB_SPACES];

    /** Of fewer users or content than this no percentage is told: "100%" of one user says nothing. */
    public const MIN_FOR_SHARE = 5;

    /** Days between the active users and who writes, beyond which a share of the two says nothing. */
    private const MAX_DAYS_APART = 7;

    public readonly Series $series;
    private Module $module;
    private ?int $now;
    /** @var array<string, array<string, int>>|null enabled users by language and time zone, read once per page */
    private ?array $profiles = null;

    /**
     * @param bool $allSpaces list the private spaces too, whoever asks (for
     *  the console); otherwise only the spaces the current user can see
     * @param int|null $group the tab "Groups" for the members of this group (see People::groups())
     */
    public function __construct(string $range = Series::RANGE_30D, ?Module $module = null, ?int $now = null, private readonly bool $allSpaces = false,
        private readonly ?int $group = null)
    {
        $this->module = $module ?? Yii::$app->getModule('community-insights');
        $this->now = $now;
        $this->series = new Series($range, $now);
    }

    public static function tabLabels(): array
    {
        return [
            self::TAB_OVERVIEW => Yii::t('CommunityInsightsModule.base', 'Overview'),
            self::TAB_ENGAGEMENT => Yii::t('CommunityInsightsModule.base', 'Engagement'),
            self::TAB_USERS => Yii::t('CommunityInsightsModule.base', 'Users'),
            self::TAB_GROUPS => Yii::t('CommunityInsightsModule.base', 'Groups'),
            self::TAB_ONLINE => Yii::t('CommunityInsightsModule.base', 'Online'),
            self::TAB_CONTENT => Yii::t('CommunityInsightsModule.base', 'Content'),
            self::TAB_INTERACTIONS => Yii::t('CommunityInsightsModule.base', 'Interactions'),
            self::TAB_FILES => Yii::t('CommunityInsightsModule.base', 'Files'),
            self::TAB_SPACES => Yii::t('CommunityInsightsModule.base', 'Spaces'),
        ];
    }

    /**
     * @return array{kpis: array, charts: array, tables: array}
     */
    public function tab(string $tab): array
    {
        $data = match ($tab) {
            self::TAB_USERS => $this->users(),
            self::TAB_GROUPS => $this->groups(),
            self::TAB_ONLINE => $this->online(),
            self::TAB_CONTENT => $this->content(),
            self::TAB_FILES => $this->files(),
            self::TAB_SPACES => $this->spaces(),
            self::TAB_ENGAGEMENT => $this->engagement(),
            self::TAB_INTERACTIONS => $this->interactions(),
            default => $this->overview(),
        };
        // Where the measured values start: everything before is either
        // rebuilt (marked) or absent, depending on the figure.
        $data['periodNotes'] = $this->series->notes();
        // The groups are read from the tables of HumHub, up to yesterday.
        if ($tab !== self::TAB_GROUPS && $this->series->pendingNote() !== null) {
            $data['periodNotes'][] = $this->series->pendingNote();
        }
        // Before anything is recorded the reason is another one.
        $data['noData'] = $this->series->firstMeasuredDay() === null ? null : $this->series->noData();
        $data['recordingSince'] = $tab === self::TAB_GROUPS ? null : $this->series->firstMeasuredDay();

        return $data;
    }

    private function overview(): array
    {
        $s = $this->series;
        $now = $this->liveCounts();

        return [
            'kpis' => [
                $this->usersKpi(),
                $this->activeNowKpi($now),
                $this->activeMonthKpi(),
                $this->kpi(Metrics::label(Metrics::SPACES_TOTAL), $s->latest(Metrics::SPACES_TOTAL), $this->change(Metrics::SPACES_TOTAL)),
                $this->kpi(Metrics::label(Metrics::CONTENT_TOTAL), $s->latest(Metrics::CONTENT_TOTAL), $this->change(Metrics::CONTENT_TOTAL)),
                $this->kpi(Metrics::label(Metrics::FILES_SIZE), $s->latest(Metrics::FILES_SIZE), $this->change(Metrics::FILES_SIZE), Metrics::UNIT_BYTES),
            ],
            'charts' => [
                $this->chart('users-total', Metrics::label(Metrics::USERS_TOTAL), 'line', [
                    $this->one(Metrics::USERS_TOTAL),
                ]),
                $this->activeUsersChart(),
                $this->chart('content-new', Metrics::label(Metrics::CONTENT_NEW), 'column', [
                    $this->one(Metrics::CONTENT_NEW),
                ]),
                $this->chart('online-peak', Metrics::label(Metrics::ONLINE_MAX), 'line', [
                    $this->one(Metrics::ONLINE_MAX),
                ]),
            ],
            'tables' => [],
        ];
    }

    private function users(): array
    {
        $s = $this->series;
        $status = $s->get(Metrics::USERS_STATUS, array_values(Metrics::USER_STATUSES));
        // The average of the days: a Sunday and a Monday say very different things.
        $active = $s->averages([Metrics::ACTIVE_DAY, Metrics::ACTIVE_MONTH]);
        $dau = $active[Metrics::ACTIVE_DAY] ?? null;
        $mau = $active[Metrics::ACTIVE_MONTH] ?? null;
        $activation = $this->activation(new People($s));
        $rows = [];
        foreach ($status as $dimension => $one) {
            $values = $one['values'];
            $rows[] = [Metrics::dimensionLabel(Metrics::USERS_STATUS, $dimension), $values === [] ? null : end($values)];
        }

        return [
            'kpis' => [
                $this->usersKpi(),
                $this->flow(Metrics::USERS_NEW),
                ...$activation['kpis'],
                $this->kpi(Metrics::dimensionLabel(Metrics::USERS_STATUS, 'need_approval'), $s->latest(Metrics::USERS_STATUS, ['need_approval'])),
                $this->kpi(Metrics::label(Metrics::USERS_NEVER_LOGGED_IN), $s->latest(Metrics::USERS_NEVER_LOGGED_IN),
                    Yii::t('CommunityInsightsModule.base', 'Only enabled accounts are counted')),
                $this->kpi(Yii::t('CommunityInsightsModule.base', 'Stickiness'), $dau !== null && $mau ? (int)round($dau / $mau * 100) : null,
                    Yii::t('CommunityInsightsModule.base', 'Of the monthly active users, how many come on an average day'), 'percent', Metrics::ACTIVE_MONTH),
            ],
            'charts' => [
                $this->chart('users-total', Metrics::label(Metrics::USERS_TOTAL), 'line', [$this->one(Metrics::USERS_TOTAL)]),
                $this->chart('users-new', Metrics::label(Metrics::USERS_NEW), 'column', [$this->one(Metrics::USERS_NEW)]),
                ...$activation['charts'],
                $this->activeUsersChart(),
                $this->profileChart('users-language', Metrics::USERS_LANGUAGE),
                $this->profileChart('users-timezone', Metrics::USERS_TIMEZONE),
            ],
            'alerts' => $activation['alerts'],
            'tables' => [
                $this->table('users-status', Metrics::label(Metrics::USERS_STATUS),
                    [Yii::t('CommunityInsightsModule.base', 'Status'), Yii::t('CommunityInsightsModule.base', 'Users')], ['text', 'count'], $rows),
                $this->profileTable('users-language', Metrics::USERS_LANGUAGE, Yii::t('CommunityInsightsModule.base', 'Language')),
                $this->profileTable('users-timezone', Metrics::USERS_TIMEZONE, Yii::t('CommunityInsightsModule.base', 'Time zone')),
            ],
        ];
    }

    /**
     * Who writes, not only who reads: writers, concentration, reactivations,
     * spaces alive, the cohorts and the hours of publication.
     */
    private function engagement(): array
    {
        $s = $this->series;
        $participation = $this->participation(new People($s));
        $writers = $participation['wrote'];
        [$activeMonth, $activeDay] = $this->activeMonth();
        if ($activeDay !== null && $activeDay < date('Y-m-d', strtotime($s->lastEnded . ' -' . self::MAX_DAYS_APART . ' days'))) {
            // Too old to be compared with who writes now.
            $activeMonth = $activeDay = null;
        }
        // Writers are read from the content tables, active users from the
        // sessions: someone who writes without a session (REST API, e-mail)
        // is a writer but not an active user. A share above 100% would only
        // confuse: it is capped.
        $ratio = $writers !== null && $activeMonth >= self::MIN_FOR_SHARE ? min(100, (int)round($writers / $activeMonth * 100)) : null;

        // The cohorts: size and share still active, most recent first.
        $sizes = $s->get(Metrics::COHORT_SIZE);
        $actives = $s->get(Metrics::COHORT_ACTIVE);
        $rows = [];
        foreach ($sizes as $cohort => $one) {
            $size = $this->last($one['values']);
            $active = $this->last($actives[$cohort]['values'] ?? []);
            if ($size !== null && $size > 0) {
                $rows[] = [$cohort, $size, $size >= self::MIN_FOR_SHARE ? $active : null];
            }
        }
        usort($rows, static fn(array $a, array $b) => strcmp((string)$b[0], (string)$a[0]));
        $rows = array_slice($rows, 0, 24);
        $cohorts = $this->table('cohorts', Yii::t('CommunityInsightsModule.base', 'Cohorts by month of registration'), [
            Yii::t('CommunityInsightsModule.base', 'Registered in'),
            Yii::t('CommunityInsightsModule.base', 'Users'),
            Yii::t('CommunityInsightsModule.base', 'Active in the last 30 days (%)'),
        ], ['text', 'count', 'count'], $rows);
        $cohorts['note'] = self::smallCohortsNote();
        $cohorts['waiting'] = array_filter(array_column($rows, 2), 'is_int') === [] ? $this->waiting(Metrics::COHORT_ACTIVE) : null;

        $heatmap = (new Engagement())->publishingHeatmap(90);
        $heatmap['days'] = self::weekdayLabels();

        return [
            'kpis' => [
                ...$participation['kpis'],
                $this->kpi(Yii::t('CommunityInsightsModule.base', 'Writers among the active'), $ratio,
                    Yii::t('CommunityInsightsModule.base', 'Share of the monthly active users who write content or comments')
                        . ($activeDay === null ? '' : '. ' . $this->notRecordedSince($activeDay)), 'percent', Metrics::ACTIVE_MONTH),
                $this->kpi(Metrics::label(Metrics::AUTHORS_CONCENTRATION), $s->latest(Metrics::AUTHORS_CONCENTRATION),
                    Yii::t('CommunityInsightsModule.base', 'Share of the last 30 days written by the 10 most active authors'), 'percent'),
                $this->kpi(Metrics::label(Metrics::SPACES_ACTIVE), $s->latest(Metrics::SPACES_ACTIVE),
                    Yii::t('CommunityInsightsModule.base', 'Spaces with content in the last 30 days')),
                $this->kpi(Metrics::label(Metrics::USERS_REACTIVATED),
                    // Not known yet is not 0.
                    $this->waiting(Metrics::USERS_REACTIVATED) === null ? $s->total(Metrics::USERS_REACTIVATED) : null,
                    $s->label(), Metrics::UNIT_COUNT, Metrics::USERS_REACTIVATED),
            ],
            'charts' => [
                ...$participation['charts'],
                $this->chart('authors', Yii::t('CommunityInsightsModule.base', 'Participants'), 'line', [
                    $this->one(Metrics::AUTHORS_DAY), $this->one(Metrics::AUTHORS_WEEK), $this->one(Metrics::AUTHORS_MONTH),
                ]),
                $this->chart('concentration', Yii::t('CommunityInsightsModule.base', 'Concentration of the contributions'), 'line', [
                    $this->one(Metrics::AUTHORS_CONCENTRATION), $this->one(Metrics::AUTHORS_CONCENTRATION_CONTENT),
                ]),
                $this->chart('spaces-active', Metrics::label(Metrics::SPACES_ACTIVE), 'line', [
                    $this->one(Metrics::SPACES_ACTIVE),
                ]),
                $this->chart('reactivated', Metrics::label(Metrics::USERS_REACTIVATED), 'column', [
                    $this->one(Metrics::USERS_REACTIVATED),
                ]),
            ],
            'tables' => [
                $cohorts,
                $this->cohortTriangle(),
            ],
            'alerts' => $participation['alerts'],
            'heatmap' => [
                'title' => Yii::t('CommunityInsightsModule.base', 'When the community writes'),
                'sheet' => Yii::t('CommunityInsightsModule.base', 'Publishing'),
                'header' => Yii::t('CommunityInsightsModule.base', 'Content created'),
                'note' => Yii::t('CommunityInsightsModule.base', 'Content created per weekday and hour, last 90 days. Times of the platform ({timeZone}).', [
                    'timeZone' => Yii::$app->timeZone,
                ]),
                'tooltip' => Yii::t('CommunityInsightsModule.base', '{day} {hour}:00: {count} content items created'),
                'empty' => $heatmap['total'] === 0,
                'days' => $heatmap['days'],
                'rows' => $heatmap['rows'],
                'max' => $heatmap['max'],
            ],
        ];
    }

    /**
     * The classic retention triangle: one row per cohort, one column per
     * month since the registration, the share of the cohort still active in
     * the 30 days up to the end of that month. The cells before the start
     * of the recording stay empty: the activity of a day is not rebuildable.
     *
     * Up to now, whatever the period. Only what the table shows is read: the 12 most recent cohorts (from the
     * users, as the daily run does) and the last week of each of their
     * months, by range on the primary key. A month whose last day has no
     * value (the cron jobs did not run) takes the last value of its last week.
     */
    private function cohortTriangle(): array
    {
        $cohorts = (new Query())
            ->select(['cohort' => "DATE_FORMAT(created_at, '%Y-%m')", 'n' => 'COUNT(*)'])
            ->groupBy(['cohort'])
            ->from('user')
            ->where(['!=', 'status', \humhub\modules\user\models\User::STATUS_SOFT_DELETED])
            ->andWhere(['IS NOT', 'created_at', null])
            ->orderBy(['cohort' => SORT_DESC])
            ->limit(12)
            ->all();
        $sizes = array_column($cohorts, 'n', 'cohort');
        $cohorts = array_map('strval', array_keys($sizes));
        $byCohort = array_fill_keys($cohorts, []);
        if ($cohorts !== []) {
            $rows = (new Query())
                ->select(['day', 'dimension', 'value'])
                ->from(DailyValue::tableName())
                ->where(['between', 'day', min($cohorts) . '-01', $this->series->yesterday])
                ->andWhere(['metric' => Metrics::COHORT_ACTIVE, 'dimension' => $cohorts])
                ->andFilterWhere(['>=', 'day', $this->series->availableFrom(Metrics::COHORT_ACTIVE)])
                ->andWhere(new Expression('day > LAST_DAY(day) - INTERVAL 7 DAY'))
                ->orderBy(['day' => SORT_ASC])
                ->all();
            foreach ($rows as $row) {
                // Ordered by day: the last day of each month wins.
                $byCohort[(string)$row['dimension']][substr((string)$row['day'], 0, 7)] = (int)$row['value'];
            }
        }

        $months = range(0, 12);
        $columns = array_merge(
            [Yii::t('CommunityInsightsModule.base', 'Registered in')],
            array_map(static fn(int $m) => '+' . $m, $months)
        );
        $tableRows = [];
        $measured = false;
        foreach ($byCohort as $cohort => $values) {
            $row = [$cohort];
            foreach ($months as $m) {
                // The share at the end of the m-th month after the registration.
                $month = date('Y-m', strtotime($cohort . '-01 +' . $m . ' months'));
                $endOfMonth = date('Y-m-t', strtotime($month . '-01'));
                $row[] = $endOfMonth > $this->series->yesterday || $sizes[$cohort] < self::MIN_FOR_SHARE ? null : ($values[$month] ?? null);
            }
            $measured = $measured || $values !== [];
            $tableRows[] = $row;
        }

        return [
            'id' => 'cohorts-triangle',
            'title' => Yii::t('CommunityInsightsModule.base', 'Retention of the cohorts'),
            'note' => Yii::t('CommunityInsightsModule.base', 'Share of the cohort active in the 30 days up to the end of each month after the registration (+0 is the month of the registration itself), in percent. The empty cells are the months before the start of the recording or not ended yet: the activity of a day cannot be rebuilt. The most recent 12 cohorts.') . ' ' . self::smallCohortsNote(),
            'waiting' => $measured ? null : $this->waiting(Metrics::COHORT_ACTIVE, true),
            'columns' => $columns,
            'formats' => array_merge(['text'], array_fill(0, count($months), 'percent')),
            'rows' => $tableRows,
        ];
    }

    private function online(): array
    {
        $s = $this->series;
        $devices = $this->devices();
        $now = $this->liveCounts();
        $peak = $s->sum(Metrics::ONLINE_MAX)['values'];
        $peak = array_filter($peak, 'is_int');
        // On its own: the bots can be many more than the users.
        $guests = $this->chart('online-guests', Metrics::label(Metrics::ONLINE_GUESTS_MAX), 'line', [$this->one(Metrics::ONLINE_GUESTS_MAX)]);
        $guests['note'] = Yii::t('CommunityInsightsModule.base', 'Visitors not signed in, search engines and bots included.');

        return [
            'kpis' => [
                $this->activeNowKpi($now),
                $this->kpi(Yii::t('CommunityInsightsModule.base', 'Online now'), $now['users'],
                    Yii::t('CommunityInsightsModule.base', 'Users whose session has not ended: they may have left hours ago')),
                $this->kpi(Yii::t('CommunityInsightsModule.base', 'Guests now'), $now['guests'],
                    Yii::t('CommunityInsightsModule.base', 'Visitors not signed in, search engines and bots included')),
                $this->kpi(Yii::t('CommunityInsightsModule.base', 'Peak in the period'), $peak === [] ? null : max($peak), $s->label()),
            ],
            'charts' => [
                $this->lastDay(),
                $this->chart('online-daily', Yii::t('CommunityInsightsModule.base', 'Users online per day'), 'line', [
                    $this->one(Metrics::ONLINE_MAX), $this->one(Metrics::ONLINE_AVG), $this->one(Metrics::ONLINE_ACTIVE_MAX),
                ]),
                $guests,
                ...$devices['charts'],
            ],
            'tables' => $devices['tables'],
            'heatmap' => $this->heatmap(),
            'alerts' => $devices['alerts'],
        ];
    }

    /**
     * Devices, browsers and systems of the signed-in users: the users per
     * day by device over the period, and the last 30 days per category.
     *
     * @return array{charts: array, tables: array, alerts: array}
     */
    private function devices(): array
    {
        try {
            return $this->readDevices();
        } catch (\Throwable $e) {
            Yii::error($e, 'community-insights');

            return ['charts' => [], 'tables' => [], 'alerts' => [['level' => 'warning', 'text' => Yii::t('CommunityInsightsModule.base',
                'Devices and browsers cannot be read now: the error was logged. The other figures are not affected.')]]];
        }
    }

    /**
     * @return array{charts: array, tables: array, alerts: array}
     */
    private function readDevices(): array
    {
        $devices = new Devices($this->module);
        $since = $devices->since();
        $alerts = [];
        if (!$devices->isEnabled()) {
            $alerts[] = ['level' => 'info', 'text' => Yii::t('CommunityInsightsModule.base',
                'Devices and browsers: not recorded. The recording is off until it is switched on in the settings of the module.')];
        }
        if ($since === null) {
            return ['charts' => [], 'tables' => [], 'alerts' => $alerts];
        }
        $note = Yii::t('CommunityInsightsModule.base', 'Signed-in users, recorded since {date}. A user with two devices on the same day counts in both. Per week or month: the average per day.',
            ['date' => Yii::$app->formatter->asDate($since, 'medium')]);
        $charts = [];
        foreach ([['devices-type', Metrics::DEVICES_TYPE, 'device', Devices::DEVICES], ['devices-access', Metrics::DEVICES_ACCESS, 'access', Devices::ACCESSES]] as [$id, $metric, $kind, $values]) {
            // Only the categories seen in the period: no empty series.
            $series = [];
            foreach ($values as $value) {
                $one = $this->one($metric, [$value], Devices::label($kind, $value), $value);
                if (array_filter($one['values'] ?? [], 'is_int') !== []) {
                    $series[] = $one;
                }
            }
            if ($series === []) {
                $series[] = $this->one($metric, [$values[0]], Devices::label($kind, $values[0]), $values[0]);
            }
            $chart = $this->chart($id, Metrics::label($metric), 'column', $series, true);
            $chart['note'] = $note;
            $charts[] = $chart;
        }

        foreach ([['devices-browser', Metrics::DEVICES_BROWSER], ['devices-os', Metrics::DEVICES_OS]] as [$id, $metric]) {
            $chart = $this->chart($id, Metrics::label($metric), 'column', $this->grouped($metric, $this->topDimensions($metric)), true);
            $chart['note'] = $note;
            $charts[] = $chart;
        }

        $last = $devices->lastDays($this->series->yesterday);
        $table = function (string $id, string $title, string $kind, array $counts) use ($last): array {
            $rows = [];
            foreach ($counts as $value => $users) {
                $rows[] = [Devices::label($kind, (string)$value), $users, $last['users'] > 0 ? round($users / $last['users'] * 100, 1) : null];
            }
            $table = $this->table($id, $title, [
                $title,
                Yii::t('CommunityInsightsModule.base', 'Users'),
                Yii::t('CommunityInsightsModule.base', 'Share of the users (%)'),
            ], ['text', 'count', 'decimal'], $rows);
            $table['note'] = Yii::t('CommunityInsightsModule.base', 'Signed-in users of the last 30 days ({users}), each counted once per line: the shares can add up to more than 100%.',
                ['users' => Yii::$app->formatter->asInteger($last['users'])]);

            return $table;
        };

        // Device by access: how each kind of device reaches the platform.
        $crossRows = [];
        foreach ($last['device'] as $device => $users) {
            $browser = $last['cross'][$device]['browser'] ?? 0;
            $app = $last['cross'][$device]['app'] ?? 0;
            // The share is of the users of the device, who may have used both.
            $crossRows[] = [Devices::label('device', (string)$device), $browser, $app, $users > 0 ? round($app / $users * 100, 1) : null];
        }
        $cross = $this->table('devices-cross', Yii::t('CommunityInsightsModule.base', 'Device and access'), [
            Yii::t('CommunityInsightsModule.base', 'Device'),
            Yii::t('CommunityInsightsModule.base', 'With a browser'),
            Yii::t('CommunityInsightsModule.base', 'With the HumHub app'),
            Yii::t('CommunityInsightsModule.base', 'Share with the app (%)'),
        ], ['text', 'count', 'count', 'decimal'], $crossRows);
        $cross['note'] = Yii::t('CommunityInsightsModule.base', 'Signed-in users of the last 30 days by device, split by the way they came: a browser or the HumHub app. A user who used both on the same device counts in both columns. The share is of all the users of the device.');

        return [
            'charts' => $charts,
            'tables' => [
                $table('devices-device', Yii::t('CommunityInsightsModule.base', 'Device'), 'device', $last['device']),
                $table('devices-access', Yii::t('CommunityInsightsModule.base', 'Access'), 'access', $last['access']),
                $cross,
                $table('devices-browser', Yii::t('CommunityInsightsModule.base', 'Browser'), 'browser', $last['browser']),
                $table('devices-os', Yii::t('CommunityInsightsModule.base', 'System'), 'os', $last['os']),
            ],
            'alerts' => $alerts,
        ];
    }

    /**
     * Enabled users by a dimension of their profile, over time.
     */
    private function profileChart(string $id, string $metric): array
    {
        $chart = $this->chart($id, Metrics::label($metric), 'line', $this->grouped($metric, $this->topDimensions($metric)));
        $chart['note'] = Yii::t('CommunityInsightsModule.base', 'Recorded at each daily run, not rebuilt for the days before.');

        return $chart;
    }

    /**
     * Enabled users by a dimension of their profile, read now, the most
     * frequent first.
     */
    private function profileTable(string $id, string $metric, string $column): array
    {
        try {
            $this->profiles ??= Collector::profiles();
        } catch (\Throwable $e) {
            Yii::error($e, 'community-insights');
            $this->profiles = [];
        }
        $rows = [];
        $total = 0;
        foreach ($this->profiles[$metric] ?? [] as $dimension => $value) {
            $rows[] = [Metrics::dimensionLabel($metric, (string)$dimension), $value];
            $total += $value;
        }
        usort($rows, static fn(array $a, array $b) => $b[1] <=> $a[1]);
        foreach ($rows as $i => $row) {
            $rows[$i][] = $total > 0 ? round($row[1] / $total * 100, 1) : null;
        }
        $table = $this->table($id, Metrics::label($metric), [
            $column,
            Yii::t('CommunityInsightsModule.base', 'Users'),
            Yii::t('CommunityInsightsModule.base', 'Share of the users (%)'),
        ], ['text', 'count', 'decimal'], $rows);
        $table['note'] = Yii::t('CommunityInsightsModule.base', 'Enabled users, from their profile now.');

        return $table;
    }

    private function content(): array
    {
        $s = $this->series;
        $types = $this->topDimensions(Metrics::CONTENT_TOTAL);
        $totals = $this->grouped(Metrics::CONTENT_TOTAL, $types);
        $new = $this->grouped(Metrics::CONTENT_NEW, $types);
        $rows = $rebuilt = [];
        foreach ($s->get(Metrics::CONTENT_TOTAL) as $type => $one) {
            $values = $one['values'];
            $current = $values === [] ? null : end($values);
            $created = $s->total(Metrics::CONTENT_NEW, [$type]);
            if ($current || $created) {
                $rows[] = [Metrics::contentTypeLabel($type), $current, $created];
                $rebuilt[] = [false, self::lastRebuilt($one), in_array(true, $s->sum(Metrics::CONTENT_NEW, [$type])['rebuilt'], true)];
            }
        }
        // The most published first, each row with its marks.
        $order = array_keys($rows);
        usort($order, static fn(int $a, int $b) => ($rows[$b][1] ?? 0) <=> ($rows[$a][1] ?? 0));
        $rows = array_map(static fn(int $i) => $rows[$i], $order);
        $rebuilt = array_map(static fn(int $i) => $rebuilt[$i], $order);
        $answers = $this->answers();

        return [
            'alerts' => $answers['alerts'],
            'kpis' => [
                $this->kpi(Metrics::label(Metrics::CONTENT_TOTAL), $s->latest(Metrics::CONTENT_TOTAL), $this->change(Metrics::CONTENT_TOTAL)),
                $this->flow(Metrics::CONTENT_NEW),
                $this->flow(Metrics::COMMENTS_NEW),
                $this->flow(Metrics::LIKES_NEW),
                ...$answers['kpis'],
            ],
            'charts' => [
                $this->chart('content-total', Yii::t('CommunityInsightsModule.base', 'Content by type'), 'line', $totals),
                $this->chart('content-new', Yii::t('CommunityInsightsModule.base', 'New content by type'), 'column', $new, true),
                $this->chart('interactions', Yii::t('CommunityInsightsModule.base', 'Comments and likes'), 'line', [
                    $this->one(Metrics::COMMENTS_NEW), $this->one(Metrics::LIKES_NEW),
                ]),
                $this->chart('interactions-total', Yii::t('CommunityInsightsModule.base', 'Comments and likes in total'), 'line', [
                    $this->one(Metrics::COMMENTS_TOTAL), $this->one(Metrics::LIKES_TOTAL),
                ]),
                ...$answers['charts'],
            ],
            'tables' => [
                $this->table('content-types', Yii::t('CommunityInsightsModule.base', 'Content by type'), [
                    Yii::t('CommunityInsightsModule.base', 'Type'),
                    $s->to < $s->today
                        ? Yii::t('CommunityInsightsModule.base', 'Published at the end of the period')
                        : Yii::t('CommunityInsightsModule.base', 'Published now'),
                    Yii::t('CommunityInsightsModule.base', 'New in the period'),
                ], ['text', 'count', 'count'], $rows, $rebuilt),
            ],
        ];
    }

    /**
     * How much content gets an answer, and how fast (see Answers). An error
     * here leaves the other figures of the tab alone.
     *
     * @return array{kpis: array, charts: array, alerts: array}
     */
    private function answers(): array
    {
        try {
            $answers = (new Answers($this->series))->compute();
        } catch (\Throwable $e) {
            Yii::error($e, 'community-insights');

            return ['kpis' => [], 'charts' => [], 'alerts' => [['level' => 'warning', 'text' => Yii::t('CommunityInsightsModule.base', 'The answers to the content cannot be read now: the error was logged. The other figures are not affected.')]]];
        }
        $labels = [
            Answers::COMMENT => Yii::t('CommunityInsightsModule.base', 'With comments'),
            Answers::LIKE => Yii::t('CommunityInsightsModule.base', 'Only likes'),
            Answers::NONE => Yii::t('CommunityInsightsModule.base', 'No answer'),
        ];
        $series = [];
        foreach ($labels as $kind => $label) {
            $series[] = $this->fromSeries(['values' => $answers['periods'][$kind], 'rebuilt' => []], $label, $kind);
        }
        $chart = $this->chart('answers', Yii::t('CommunityInsightsModule.base', 'Answers to the content'), 'column', $series, true);
        $chart['note'] = self::answersNote();
        $chart['empty'] = Yii::t('CommunityInsightsModule.base', 'No content of this period can be counted yet: it needs {days} days to be answered.', ['days' => Answers::DAYS]);

        $none = $answers['total'] > 0 ? null : $chart['empty'];
        [$share, $few] = self::share($answers['answered'], $answers['total']);

        return [
            'kpis' => [
                $this->kpi(Yii::t('CommunityInsightsModule.base', 'Content with an answer'), $share,
                    $none ?? $few ?? Yii::t('CommunityInsightsModule.base', 'A comment or a like of another user within {days} days', ['days' => Answers::DAYS]), 'percent'),
                $this->kpi(Yii::t('CommunityInsightsModule.base', 'Time to the first answer'), $answers['minutes'],
                    $none ?? Yii::t('CommunityInsightsModule.base', 'The median: half of the answers came earlier'), 'minutes'),
            ],
            'charts' => [$chart],
            'alerts' => [],
        ];
    }

    /**
     * What the answers are, for the chart and the notes of the export.
     */
    public static function answersNote(): string
    {
        return Yii::t('CommunityInsightsModule.base', 'Published content by the answers of other users in the {days} days after it. The most recent content is left out until those days have passed; a week or a month appears when all its content can be counted. Read from what exists now: deleted content, comments and likes are not counted.',
            ['days' => Answers::DAYS]);
    }

    /**
     * Private messages, reports and friendships, each only when its module
     * is there: the others are listed in 'alerts' with the reason.
     */
    private function interactions(): array
    {
        $s = $this->series;
        $interactions = new Interactions($this->module);
        $kpis = [];
        $charts = [];
        if ($interactions->isActive(Interactions::SOURCE_MESSAGES)) {
            $kpis[] = $this->flow(Metrics::MESSAGES_NEW);
            $kpis[] = $this->flow(Metrics::MESSAGES_CONVERSATIONS);
            $charts[] = $this->chart('messages', Interactions::label(Interactions::SOURCE_MESSAGES), 'line', [
                $this->one(Metrics::MESSAGES_NEW), $this->one(Metrics::MESSAGES_CONVERSATIONS),
            ]);
            $senders = $this->chart('messages-senders', Metrics::label(Metrics::MESSAGES_SENDERS), 'line', [$this->one(Metrics::MESSAGES_SENDERS)]);
            if ($s->step !== Series::STEP_DAY) {
                $senders['note'] = Yii::t('CommunityInsightsModule.base', 'Per week or month: the average per day.');
            }
            $charts[] = $senders;
        }
        if ($interactions->isActive(Interactions::SOURCE_REPORTS)) {
            $kpis[] = $this->flow(Metrics::REPORTS_NEW);
            $kpis[] = $this->kpi(Metrics::label(Metrics::REPORTS_OPEN), $s->latest(Metrics::REPORTS_OPEN),
                Yii::t('CommunityInsightsModule.base', 'Not handled yet by an administrator'));
            $reasons = array_merge(array_values(Interactions::REPORT_REASONS), ['other']);
            $chart = $this->chart('reports', Yii::t('CommunityInsightsModule.base', 'New reports by reason'), 'column',
                array_map(fn(string $reason) => $this->one(Metrics::REPORTS_NEW, [$reason], Metrics::dimensionLabel(Metrics::REPORTS_NEW, $reason), $reason),
                    $reasons), true);
            $chart['note'] = Yii::t('CommunityInsightsModule.base', 'A report is deleted when an administrator handles it: before the recording, only the reports still open are counted.');
            $charts[] = $chart;
            $charts[] = $this->chart('reports-open', Metrics::label(Metrics::REPORTS_OPEN), 'line', [$this->one(Metrics::REPORTS_OPEN)]);
        }
        if ($interactions->isActive(Interactions::SOURCE_FRIENDSHIPS)) {
            $kpis[] = $this->flow(Metrics::FRIENDSHIPS_NEW);
            $charts[] = $this->chart('friendships', Metrics::label(Metrics::FRIENDSHIPS_NEW), 'column', [$this->one(Metrics::FRIENDSHIPS_NEW)]);
        }

        return [
            'kpis' => $kpis,
            'charts' => $charts,
            'tables' => [],
            'alerts' => $interactions->alerts(),
        ];
    }

    private function files(): array
    {
        $s = $this->series;
        $counts = $s->get(Metrics::FILES_COUNT, FileCategory::ALL);
        $sizes = $s->get(Metrics::FILES_SIZE, FileCategory::ALL);
        $totalSize = (int)$s->latest(Metrics::FILES_SIZE);
        $totalRebuilt = self::lastRebuilt($s->sum(Metrics::FILES_SIZE));
        $rows = $rebuilt = [];
        foreach (FileCategory::ALL as $category) {
            $count = $this->last($counts[$category]['values'] ?? []);
            $size = $this->last($sizes[$category]['values'] ?? []);
            $rows[] = [
                FileCategory::label($category),
                $count,
                $size,
                $count ? (int)round($size / $count) : null,
                $totalSize > 0 && $size !== null ? round($size / $totalSize * 100, 1) : null,
            ];
            $marks = [self::lastRebuilt($counts[$category] ?? []), self::lastRebuilt($sizes[$category] ?? [])];
            $rebuilt[] = [false, ...$marks, $marks[0] || $marks[1], $marks[1] || $totalRebuilt];
        }
        $byCategory = fn(string $metric) => array_map(fn(string $category) => $this->one($metric, [$category], FileCategory::label($category), $category),
            FileCategory::ALL);

        return [
            'kpis' => [
                $this->kpi(Metrics::label(Metrics::FILES_COUNT), $s->latest(Metrics::FILES_COUNT), $this->change(Metrics::FILES_COUNT)),
                $this->kpi(Metrics::label(Metrics::FILES_SIZE), $s->latest(Metrics::FILES_SIZE), $this->change(Metrics::FILES_SIZE), Metrics::UNIT_BYTES),
                $this->flow(Metrics::FILES_NEW),
                $this->flow(Metrics::FILES_NEW_SIZE),
            ],
            'charts' => [
                $this->chart('files-size', Metrics::label(Metrics::FILES_SIZE), 'line', [$this->one(Metrics::FILES_SIZE)], false, Metrics::UNIT_BYTES),
                $this->chart('files-new-size', Yii::t('CommunityInsightsModule.base', 'Size of the files uploaded by type'), 'column',
                    $byCategory(Metrics::FILES_NEW_SIZE), true, Metrics::UNIT_BYTES),
                $this->chart('files-new', Yii::t('CommunityInsightsModule.base', 'Files uploaded by type'), 'column',
                    $byCategory(Metrics::FILES_NEW), true),
            ],
            'tables' => [
                $this->table('files-types', Yii::t('CommunityInsightsModule.base', 'Files by type'), [
                    Yii::t('CommunityInsightsModule.base', 'Type'),
                    Yii::t('CommunityInsightsModule.base', 'Files'),
                    Yii::t('CommunityInsightsModule.base', 'Size'),
                    Yii::t('CommunityInsightsModule.base', 'Average size'),
                    Yii::t('CommunityInsightsModule.base', 'Share of the storage (%)'),
                ], ['text', 'count', 'bytes', 'bytes', 'decimal'], $rows, $rebuilt),
            ],
        ];
    }

    private function spaces(): array
    {
        $s = $this->series;
        $rows = static function (array $series, string $metric): array {
            $rows = [];
            foreach ($series as $dimension => $one) {
                $values = $one['values'];
                $rows[] = [Metrics::dimensionLabel($metric, $dimension), $values === [] ? null : end($values)];
            }

            return $rows;
        };

        return [
            'kpis' => [
                $this->kpi(Metrics::label(Metrics::SPACES_TOTAL), $s->latest(Metrics::SPACES_TOTAL), $this->change(Metrics::SPACES_TOTAL)),
                $this->flow(Metrics::SPACES_NEW),
                $this->kpi(Metrics::dimensionLabel(Metrics::SPACES_STATUS, 'archived'), $s->latest(Metrics::SPACES_STATUS, ['archived'])),
            ],
            'charts' => [
                $this->chart('spaces-total', Metrics::label(Metrics::SPACES_TOTAL), 'line', [$this->one(Metrics::SPACES_TOTAL)]),
                $this->chart('spaces-new', Metrics::label(Metrics::SPACES_NEW), 'column', [$this->one(Metrics::SPACES_NEW)]),
            ],
            'tables' => [
                $this->spaceActivity(),
                $this->spacesToFollow(),
                $this->table('spaces-status', Metrics::label(Metrics::SPACES_STATUS),
                    [Yii::t('CommunityInsightsModule.base', 'Status'), Yii::t('CommunityInsightsModule.base', 'Spaces')], ['text', 'count'],
                    $rows($s->get(Metrics::SPACES_STATUS, array_values(Metrics::SPACE_STATUSES)), Metrics::SPACES_STATUS)),
                $this->table('spaces-visibility', Metrics::label(Metrics::SPACES_VISIBILITY),
                    [Yii::t('CommunityInsightsModule.base', 'Visibility'), Yii::t('CommunityInsightsModule.base', 'Spaces')], ['text', 'count'],
                    $rows($s->get(Metrics::SPACES_VISIBILITY, array_values(Metrics::SPACE_VISIBILITIES)), Metrics::SPACES_VISIBILITY)),
            ],
        ];
    }

    /**
     * Members and activity of each space in the period, the most active
     * first; the name opens the statistics of the space.
     */
    private function spaceActivity(): array
    {
        $stats = new SpaceStats($this->series);
        $ranking = $stats->ranking($this->allSpaces);
        $table = $this->table('spaces-activity', Yii::t('CommunityInsightsModule.base', 'Activity by space'), [
            Yii::t('CommunityInsightsModule.base', 'Space'),
            Yii::t('CommunityInsightsModule.base', 'Members'),
            Yii::t('CommunityInsightsModule.base', 'New members'),
            Metrics::label(Metrics::CONTENT_NEW),
            Metrics::label(Metrics::COMMENTS_NEW),
            Metrics::label(Metrics::LIKES_NEW),
            Yii::t('CommunityInsightsModule.base', 'Participants'),
        ], ['text', 'count', 'count', 'count', 'count', 'count', 'count'], $ranking['rows']);
        $table['links'] = $ranking['links'];
        $table['note'] = Yii::t('CommunityInsightsModule.base', 'In the period, from what exists now (deleted content and members who left are not counted). Participants: users who wrote, commented or liked, each once.');
        if (!$this->allSpaces) {
            $table['note'] .= ' ' . Yii::t('CommunityInsightsModule.base', 'Private spaces are listed only for the users who can see them.');
        }
        if ($ranking['total'] > count($ranking['rows'])) {
            $table['note'] .= ' ' . Yii::t('CommunityInsightsModule.base', 'The {count} most active of {total} spaces.', ['count' => count($ranking['rows']), 'total' => $ranking['total']]);
        }
        $minutes = (int)ceil($stats->cacheSeconds() / 60);
        if ($minutes > 0) {
            $table['note'] .= ' ' . Yii::t('CommunityInsightsModule.base', 'Read again every {minutes} minutes.', ['minutes' => $minutes]);
        }

        return $table;
    }

    /**
     * The spaces silent or losing activity in the last 30 days, whatever the
     * period; the name opens the statistics of the space. An error here
     * leaves the other tables alone.
     */
    private function spacesToFollow(): array
    {
        $days = ['days' => SpaceStats::FOLLOW_DAYS];
        $table = $this->table('spaces-follow', Yii::t('CommunityInsightsModule.base', 'Spaces to follow'), [
            Yii::t('CommunityInsightsModule.base', 'Space'),
            Yii::t('CommunityInsightsModule.base', 'Reason'),
            Yii::t('CommunityInsightsModule.base', 'Last content'),
            Yii::t('CommunityInsightsModule.base', 'Members'),
            Yii::t('CommunityInsightsModule.base', 'Activity, last {days} days', $days),
            Yii::t('CommunityInsightsModule.base', 'Activity, {days} days before', $days),
        ], ['text', 'text', 'date', 'count', 'count', 'count'], []);
        try {
            $list = (new SpaceStats($this->series))->toFollow($this->allSpaces);
        } catch (\Throwable $e) {
            Yii::error($e, 'community-insights');
            $table['empty'] = Yii::t('CommunityInsightsModule.base', 'The figures cannot be read. The error was logged.');

            return $table;
        }
        foreach ($list['rows'] as $row) {
            $row[1] = match ($row[1]) {
                SpaceStats::FOLLOW_NEVER => Yii::t('CommunityInsightsModule.base', 'Never any content'),
                SpaceStats::FOLLOW_SILENT => Yii::t('CommunityInsightsModule.base', 'No content for {days} days', $days),
                default => Yii::t('CommunityInsightsModule.base', 'Activity at half or less'),
            };
            $table['rows'][] = $row;
        }
        $table['links'] = $list['links'];
        $table['empty'] = Yii::t('CommunityInsightsModule.base', 'No space to follow: none is silent or losing activity.');
        $table['note'] = Yii::t('CommunityInsightsModule.base', 'Active spaces that may need attention, whatever the period selected: nothing published for {days} days, or half of the content, comments and likes of the {days} days before, or less (when there were at least {min}). Archived spaces and the ones created in the last {days} days are left out. The ones that lost most come first.',
            $days + ['min' => SpaceStats::FOLLOW_MIN_ACTIVITY]);
        if (!$this->allSpaces) {
            $table['note'] .= ' ' . Yii::t('CommunityInsightsModule.base', 'Private spaces are listed only for the users who can see them.');
        }
        if ($list['total'] > count($list['rows'])) {
            $table['note'] .= ' ' . Yii::t('CommunityInsightsModule.base', 'The first {count} of {total} spaces.', ['count' => count($list['rows']), 'total' => $list['total']]);
        }

        return $table;
    }

    /**
     * The samples of the last 24 hours.
     */
    private function lastDay(): array
    {
        $now = $this->now ?? time();
        $samples = Sample::find()
            ->where(['>=', 'sampled_at', date('Y-m-d H:i:s', $now - 86400)])
            ->andWhere(['<=', 'sampled_at', date('Y-m-d H:i:s', $now)])
            ->orderBy(['sampled_at' => SORT_ASC])
            ->all();
        $labels = [];
        $keys = [];
        $series = ['users' => [], 'active_users' => [], 'guests' => []];
        foreach ($samples as $sample) {
            $keys[] = $sample->sampled_at;
            $labels[] = Yii::$app->formatter->asTime($sample->sampled_at, 'short');
            foreach (array_keys($series) as $name) {
                $series[$name][] = (int)$sample->$name;
            }
        }
        $names = [
            'users' => Yii::t('CommunityInsightsModule.base', 'Online'),
            'active_users' => Yii::t('CommunityInsightsModule.base', 'Active'),
            'guests' => Yii::t('CommunityInsightsModule.base', 'Guests'),
        ];

        return [
            'id' => 'online-24h',
            'title' => Yii::t('CommunityInsightsModule.base', 'Last 24 hours'),
            'type' => 'line',
            'unit' => Metrics::UNIT_COUNT,
            'stacked' => false,
            'ownAxis' => true,
            'labels' => $labels,
            'keys' => $keys,
            'series' => array_map(static fn(string $name) => [
                'key' => $name,
                'label' => $names[$name],
                'values' => $series[$name],
                'rebuilt' => [],
                'partial' => false,
            ], array_keys($series)),
            'incomplete' => -1,
            'note' => Yii::t('CommunityInsightsModule.base', 'Times of the platform ({timeZone}). Guests include search engines and bots.', [
                'timeZone' => Yii::$app->timeZone,
            ]),
        ];
    }

    /**
     * Average users online per weekday and hour, over the samples kept.
     *
     * @return array{title: string, sheet: string, header: string, note: string, tooltip: string, empty: bool, days: string[], rows: array<int, array<int, int|null>>, max: int}
     */
    private function heatmap(): array
    {
        $rows = (new Query())
            ->select([
                // WEEKDAY(): 0 = Monday.
                'd' => new Expression('WEEKDAY(sampled_at)'),
                'h' => new Expression('HOUR(sampled_at)'),
                'avg' => 'AVG(users)',
                'n' => 'COUNT(*)',
            ])
            ->from(Sample::tableName())
            ->groupBy(['d', 'h'])
            ->all();
        $grid = array_fill(0, 7, array_fill(0, 24, null));
        $max = 0;
        $samples = 0;
        foreach ($rows as $row) {
            $value = (int)round((float)$row['avg']);
            $grid[(int)$row['d']][(int)$row['h']] = $value;
            $max = max($max, $value);
            $samples += (int)$row['n'];
        }
        $days = self::weekdayLabels();

        return [
            'title' => Yii::t('CommunityInsightsModule.base', 'Average users online by weekday and hour'),
            'sheet' => Yii::t('CommunityInsightsModule.base', 'Week'),
            'header' => Yii::t('CommunityInsightsModule.base', 'Average users online'),
            'note' => Yii::t('CommunityInsightsModule.base', 'Hours of the platform ({timeZone}), averaged over the samples kept (up to {days} days).', [
                'timeZone' => Yii::$app->timeZone,
                'days' => $this->module->getSampleRetentionDays(),
            ]),
            'tooltip' => Yii::t('CommunityInsightsModule.base', '{day} {hour}:00: {count} users online on average'),
            'empty' => $samples === 0,
            'days' => $days,
            'rows' => $grid,
            'max' => $max,
        ];
    }

    /**
     * Short localized names of the weekdays, Monday first.
     *
     * @return string[]
     */
    private static function weekdayLabels(): array
    {
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            // 2024-01-01 was a Monday.
            $days[] = Yii::$app->formatter->asDate('2024-01-0' . ($i + 1), 'EEE');
        }

        return $days;
    }

    /**
     * The dimensions of a metric with the highest last value, at most
     * Module::$maxChartSeries; the order is stable for a given state of the
     * platform, so that a type keeps its color.
     *
     * @return string[]
     */
    private function topDimensions(string $metric): array
    {
        $last = [];
        foreach ($this->series->get($metric) as $dimension => $one) {
            // The value at the end of the period: a type used much in the
            // past and no longer does not take the place of a current one.
            $values = array_filter($one['values'], 'is_int');
            $last[$dimension] = $values === [] ? 0 : end($values);
        }
        // It goes with the rest, in the "Other" of grouped().
        unset($last['other']);
        arsort($last);

        return array_slice(array_keys($last), 0, $this->module->maxChartSeries);
    }

    /**
     * One series per dimension in $top, plus "Other" for the rest.
     */
    private function grouped(string $metric, array $top): array
    {
        $all = $this->series->get($metric);
        $series = [];
        foreach ($top as $dimension) {
            // A type without anything in the period keeps its place, so that
            // the others keep the color they have in the chart next to it.
            $all[$dimension] ??= $this->series->get($metric, [$dimension])[$dimension] ?? null;
            if (isset($all[$dimension])) {
                $series[] = $this->fromSeries($all[$dimension], Metrics::dimensionLabel($metric, $dimension), $dimension, $this->isPartial($metric));
            }
            unset($all[$dimension]);
        }
        if ($all !== []) {
            $series[] = $this->fromSeries(Series::add($all, count($this->series->buckets())), Yii::t('CommunityInsightsModule.base', 'Other'), 'other',
                $this->isPartial($metric));
        }

        return $series;
    }

    private function one(string $metric, ?array $dimensions = null, ?string $label = null, ?string $key = null): array
    {
        return $this->fromSeries($this->series->sum($metric, $dimensions), $label ?? Metrics::label($metric), $key ?? $metric,
            $this->isPartial($metric));
    }

    /**
     * True when the value of a period not ended yet grows until it ends:
     * flows (sums), peaks and averages. A total is the state of its last
     * day, complete also for the current period.
     */
    private function isPartial(string $metric): bool
    {
        return Metrics::aggregation($metric) !== Metrics::AGG_LAST;
    }

    /**
     * @param array{values: array<int, int|null>, rebuilt: array<int, bool>} $series
     */
    private function fromSeries(array $series, string $label, string $key, bool $partial = false): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'values' => $series['values'],
            'rebuilt' => array_values($series['rebuilt']),
            'partial' => $partial,
        ];
    }

    /**
     * Daily, weekly and monthly active users: three measures with their
     * own aggregation, explained under the chart.
     */
    private function activeUsersChart(): array
    {
        $chart = $this->chart('active-users', Yii::t('CommunityInsightsModule.base', 'Active users'), 'line', [
            $this->one(Metrics::ACTIVE_DAY), $this->one(Metrics::ACTIVE_WEEK), $this->one(Metrics::ACTIVE_MONTH),
        ]);
        $chart['note'] = $this->series->step === Series::STEP_DAY
            ? Yii::t('CommunityInsightsModule.base', 'Each point: users with a request on that day, in the 7 days and in the 30 days up to that day. A user is counted once per line.')
            : Yii::t('CommunityInsightsModule.base', 'Daily: the average per day of the period. Weekly and monthly: users with a request in the 7 and 30 days up to the last day of the period. A user is counted once per line.');

        return $chart;
    }

    /**
     * "Data available after 30 days of monitoring (from May 1, 2026)" for a
     * metric that needs several days of recording and has none of them in the
     * period; null when it does not, or when the days are there. Only for what
     * has no value: who calls it checks.
     *
     * @param bool $monthEnd the value is read at the end of a month
     */
    private function waiting(string $metric, bool $monthEnd = false): ?string
    {
        $day = $this->series->availableFrom($metric);
        if ($day !== null && $monthEnd) {
            $day = date('Y-m-t', strtotime($day));
        }
        if ($day === null || $day <= ($monthEnd ? $this->series->yesterday : $this->series->lastComplete)) {
            return null;
        }

        return Yii::t('CommunityInsightsModule.base', 'Data available after {days} days of monitoring (from {date}).', [
            'days' => $this->series->daysNeeded($metric),
            // The figures of a day are there when it has ended.
            'date' => Yii::$app->formatter->asDate(date('Y-m-d', strtotime($day . ' +1 day')), 'medium'),
        ]);
    }

    private function chart(string $id, string $title, string $type, array $series, bool $stacked = false, string $unit = Metrics::UNIT_COUNT): array
    {
        $partial = array_filter($series, static fn(array $one) => $one['partial']) !== [];
        // The lines without any value yet, and when they will have one.
        $waiting = [];
        foreach ($series as $one) {
            $text = array_filter($one['values'], 'is_int') === [] ? $this->waiting($one['key']) : null;
            if ($text !== null) {
                $waiting[] = count($series) > 1 ? $one['label'] . ': ' . $text : $text;
            }
        }

        return [
            'waiting' => $waiting,
            // A week or a month not ended: its sums, peaks and averages
            // still grow (today is counted from the next daily run).
            'incomplete' => $partial ? $this->series->incomplete() : -1,
            'note' => null,
            'id' => $id,
            'title' => $title,
            'type' => $type,
            'unit' => $unit,
            'stacked' => $stacked,
            'ownAxis' => false,
            'labels' => $this->series->labels(),
            'keys' => $this->series->keys(),
            'series' => $series,
        ];
    }

    private function table(string $id, string $title, array $columns, array $formats, array $rows, array $rebuilt = []): array
    {
        return ['id' => $id, 'title' => $title, 'note' => null, 'columns' => $columns, 'formats' => $formats, 'rows' => $rows, 'rebuilt' => $rebuilt];
    }

    /**
     * Whether the last value of a series is rebuilt.
     *
     * @param array{rebuilt?: array<int, bool>} $series
     */
    private static function lastRebuilt(array $series): bool
    {
        return ($series['rebuilt'] ?? []) !== [] && end($series['rebuilt']);
    }

    private function kpi(string $label, ?int $value, ?string $hint = null, string $unit = Metrics::UNIT_COUNT, ?string $needs = null): array
    {
        // Without a value, why: the metric it needs has too few days recorded.
        if ($value === null && $needs !== null) {
            $hint = $this->waiting($needs) ?? $hint;
        }

        return ['label' => $label, 'value' => $value, 'hint' => $hint, 'unit' => $unit];
    }

    /**
     * "+12 in the period (+9 before)" for a total: its value yesterday minus
     * the one at the end of the day before the period, so that the first day
     * counts too, against the same difference of the same number of days
     * just before. "Since the start" has no period before.
     */
    private function change(string $metric): ?string
    {
        $values = array_values(array_filter($this->series->sum($metric)['values'], 'is_int'));
        if ($values === []) {
            return null;
        }
        $dayBefore = date('Y-m-d', strtotime($this->series->from . ' -1 day'));
        $start = $this->series->totalAt($metric, $dayBefore);
        // To the last complete day, like the new users, content... next to it.
        $end = $this->series->lastComplete < $this->series->from ? null : $this->series->totalAt($metric, $this->series->lastComplete);
        if ($end === null || ($start === null && count($values) < 2)) {
            return null;
        }
        // Recorded for the first time within the period: from that value.
        $change = $end - ($start ?? $values[0]);
        $formatted = $this->formatChange($metric, $change);
        $inPeriod = Yii::t('CommunityInsightsModule.base', '{change} in the period', ['change' => $formatted]);

        if ($this->series->range === Series::RANGE_ALL || !$start) {
            return $inPeriod;
        }
        $previousStart = $this->series->totalAt($metric, date('Y-m-d', strtotime($this->series->daysBefore($this->series->lastComplete)[0] . ' -1 day')));
        if ($previousStart === null) {
            return $inPeriod;
        }
        $previous = $this->formatChange($metric, $start - $previousStart);

        return Yii::t('CommunityInsightsModule.base', '{change} in the period ({before} in the previous one)', [
            'change' => $formatted,
            'before' => $previous,
        ]);
    }

    /**
     * What was created in the period, against the same number of days just
     * before it.
     */
    private function flow(string $metric): array
    {
        $before = $this->series->totalBefore($metric);
        $unit = Metrics::unit($metric);

        return $this->kpi(Metrics::label($metric), $this->series->total($metric), $this->against($before === null ? null
            : ($unit === Metrics::UNIT_BYTES ? Yii::$app->formatter->asShortSize($before, 1) : Yii::$app->formatter->asInteger($before))), $unit);
    }

    private function against(?string $before): string
    {
        return $before === null ? $this->series->label()
            : Yii::t('CommunityInsightsModule.base', '{period} ({before} in the previous one)', ['period' => $this->series->label(), 'before' => $before]);
    }

    /**
     * The users who can sign in; the accounts disabled or waiting for the
     * approval are in the total under it. Before the status was recorded
     * only the total is known.
     */
    private function usersKpi(): array
    {
        $total = $this->series->latest(Metrics::USERS_TOTAL);
        $enabled = $this->series->latest(Metrics::USERS_STATUS, ['enabled']);
        $change = $this->change(Metrics::USERS_TOTAL);
        if ($enabled === null || $total === null) {
            return $this->kpi(Metrics::label(Metrics::USERS_TOTAL), $total, $change);
        }
        $accounts = Yii::t('CommunityInsightsModule.base', '{total} accounts with the disabled ones and the ones waiting for approval', ['total' => Yii::$app->formatter->asInteger($total)]);

        return $this->kpi(Yii::t('CommunityInsightsModule.base', 'Enabled users'), $enabled, $change === null ? $accounts : $accounts . ': ' . $change);
    }

    /**
     * The monthly active users: of the last day, or of the last day that has
     * them when the cron jobs did not run for enough of the days after it.
     *
     * @return array{0: int|null, 1: string|null} the value, and its day when it is not the last one
     */
    private function activeMonth(): array
    {
        // Not from the last week or month of the charts: its value can be
        // some days old without saying so.
        $last = $this->series->lastRecordedValue(Metrics::ACTIVE_MONTH);

        return $last === null ? [null, null] : [$last['value'], $last['day'] < $this->series->lastComplete ? $last['day'] : null];
    }

    private function activeMonthKpi(): array
    {
        [$value, $day] = $this->activeMonth();

        return $this->kpi(Metrics::label(Metrics::ACTIVE_MONTH), $value, $day === null ? null : $this->notRecordedSince($day), Metrics::UNIT_COUNT, Metrics::ACTIVE_MONTH);
    }

    private function notRecordedSince(string $day): string
    {
        return Yii::t('CommunityInsightsModule.base', 'Active users of {date}: on the days after it the cron jobs did not run for long enough to count them.', ['date' => Yii::$app->formatter->asDate($day, 'medium')]);
    }

    /**
     * Who is really there; an open session can be hours old.
     */
    private function activeNowKpi(array $now): array
    {
        return $this->kpi(Yii::t('CommunityInsightsModule.base', 'Active now'), $now['active_users'],
            Yii::t('CommunityInsightsModule.base', 'A request in the last {minutes} minutes; {count} with an open session', [
                'minutes' => $this->module->getActiveMinutes(),
                'count' => $now['users'] ?? '–',
            ]));
    }

    /**
     * @return array{0: int|null, 1: string|null} the percentage, or why there is none
     */
    private static function share(int $count, int $total): array
    {
        return $total >= self::MIN_FOR_SHARE
            ? [(int)round($count / $total * 100), null]
            : [null, Yii::t('CommunityInsightsModule.base', '{count} of {total}: too few for a percentage', ['count' => $count, 'total' => $total])];
    }

    private static function smallCohortsNote(): string
    {
        return Yii::t('CommunityInsightsModule.base', 'No percentage for the months with fewer than {count} registrations: one user would move it too much.', ['count' => self::MIN_FOR_SHARE]);
    }

    /**
     * Who writes and who only likes. An error here leaves the other figures
     * of the tab alone.
     *
     * @return array{kpis: array, charts: array, alerts: array, wrote: int|null}
     */
    private function participation(People $people): array
    {
        try {
            $data = $people->participation();
        } catch (\Throwable $e) {
            Yii::error($e, 'community-insights');

            return ['kpis' => [], 'charts' => [], 'alerts' => [self::notReadable()], 'wrote' => null];
        }
        $chart = $this->chart('participation', Yii::t('CommunityInsightsModule.base', 'Who writes and who only likes'), 'column', [
            $this->fromSeries(['values' => $data['periods'][People::WROTE], 'rebuilt' => []], Yii::t('CommunityInsightsModule.base', 'Wrote content or comments'), People::WROTE, true),
            $this->fromSeries(['values' => $data['periods'][People::REACTED], 'rebuilt' => []], Yii::t('CommunityInsightsModule.base', 'Only likes'), People::REACTED, true),
        ], true);
        $chart['note'] = Yii::t('CommunityInsightsModule.base', 'Each user once per day, week or month. Read from what exists now: deleted content, comments and likes are not counted.');

        return [
            'kpis' => [
                $this->kpi(Yii::t('CommunityInsightsModule.base', 'Users who write'), $data['last'][People::WROTE],
                    Yii::t('CommunityInsightsModule.base', 'Content or comments, in the last 30 days; {count} more only liked', ['count' => $data['last'][People::REACTED]])),
            ],
            'charts' => [$chart],
            'alerts' => [],
            'wrote' => $data['last'][People::WROTE],
        ];
    }

    /**
     * What the new users do in their first days. An error here leaves the
     * other figures of the tab alone.
     *
     * @return array{kpis: array, charts: array, alerts: array}
     */
    private function activation(People $people): array
    {
        $days = ['days' => People::DAYS];
        try {
            $data = $people->activation();
        } catch (\Throwable $e) {
            Yii::error($e, 'community-insights');

            return ['kpis' => [], 'charts' => [], 'alerts' => [self::notReadable()]];
        }
        $series = [];
        foreach ([
            People::WROTE => Yii::t('CommunityInsightsModule.base', 'Wrote content or comments'),
            People::REACTED => Yii::t('CommunityInsightsModule.base', 'Only likes'),
            People::NOTHING => Yii::t('CommunityInsightsModule.base', 'Nothing'),
        ] as $kind => $label) {
            $series[] = $this->fromSeries(['values' => $data['periods'][$kind], 'rebuilt' => []], $label, $kind);
        }
        $chart = $this->chart('activation', Yii::t('CommunityInsightsModule.base', 'New users in their first {days} days', $days), 'column', $series, true);
        $chart['note'] = Yii::t('CommunityInsightsModule.base', 'Enabled users by the day they registered. The most recent ones are left out until their {days} days have passed; a week or a month appears when all its users can be counted.', $days);
        $chart['empty'] = Yii::t('CommunityInsightsModule.base', 'No new user of this period can be counted yet: each one has {days} days to start.', $days);
        [$share, $few] = $data['total'] > 0 ? self::share($data['wrote'], $data['total'])
            : [null, Yii::t('CommunityInsightsModule.base', 'No new user who registered at least {days} days ago in this period', $days)];

        return [
            'kpis' => [$this->kpi(Yii::t('CommunityInsightsModule.base', 'New users who write'), $share,
                $few ?? Yii::t('CommunityInsightsModule.base', 'Content or comments within {days} days of the registration: {count} of {total}', $days + ['count' => $data['wrote'], 'total' => $data['total']]), 'percent')],
            'charts' => [$chart],
            'alerts' => [],
        ];
    }

    private static function notReadable(): array
    {
        return ['level' => 'warning', 'text' => Yii::t('CommunityInsightsModule.base', 'Part of the figures of this tab cannot be read now: the error was logged. The others are not affected.')];
    }

    /**
     * The figures of the members of one group, or of all the users, and the
     * groups side by side. All read from the tables of HumHub: the figures
     * recorded every day do not know the groups.
     */
    private function groups(): array
    {
        $s = $this->series;
        $kept = $this->module->activeDayRetentionDays;
        $people = new People($s, $this->group);
        $members = $people->users();
        $active = $people->active($kept);
        $participation = $this->participation($people);
        $activation = $this->activation($people);
        $started = $s->from <= $s->lastEnded;
        [$from, $to] = $s->daysBefore($s->lastEnded);
        $created = function (string $label, callable $count) use ($s, $started, $from, $to): array {
            $before = $started && $s->range !== Series::RANGE_ALL ? Yii::$app->formatter->asInteger($count($from, $to)) : null;

            return $this->kpi($label, $started ? $count($s->from, $s->lastEnded) : null, $this->against($before));
        };
        $rows = $people->byGroup($kept);
        $table = $this->table('groups', Yii::t('CommunityInsightsModule.base', 'Groups compared'), [
            Yii::t('CommunityInsightsModule.base', 'Group'),
            Yii::t('CommunityInsightsModule.base', 'Members'),
            Yii::t('CommunityInsightsModule.base', 'Active in the last 30 days'),
            Yii::t('CommunityInsightsModule.base', 'Users who write'),
            Metrics::label(Metrics::CONTENT_NEW),
            Metrics::label(Metrics::COMMENTS_NEW),
            Metrics::label(Metrics::LIKES_NEW),
        ], ['text', 'count', 'count', 'count', 'count', 'count', 'count'], $rows);
        $table['note'] = Yii::t('CommunityInsightsModule.base', 'The enabled members of now; who writes, content, comments and likes in the period. A user of two groups counts in both. Groups with fewer than {count} members are not listed, so that no single person can be recognized.', ['count' => People::MIN_GROUP]);
        $table['empty'] = Yii::t('CommunityInsightsModule.base', 'No group with at least {count} members.', ['count' => People::MIN_GROUP]);

        $activeChart = $this->chart('group-active', Yii::t('CommunityInsightsModule.base', 'Active users'), 'line', [
            $this->fromSeries(['values' => $active['periods'], 'rebuilt' => []], Yii::t('CommunityInsightsModule.base', 'Active users'), 'group-active', true),
        ]);
        $activeChart['note'] = Yii::t('CommunityInsightsModule.base', 'Different users with a request in each day, week or month: only for the days recorded, kept for {days} days.', ['days' => $kept]);
        $contributions = [];
        foreach (['content' => Metrics::CONTENT_NEW, 'comment' => Metrics::COMMENTS_NEW, 'like' => Metrics::LIKES_NEW] as $name => $metric) {
            $contributions[] = $this->fromSeries(['values' => $people->createdPerPeriod($name), 'rebuilt' => []], Metrics::label($metric), $metric, true);
        }
        [$activeShare] = self::share($active['month'] ?? 0, $members);

        return [
            'kpis' => [
                $this->kpi(Yii::t('CommunityInsightsModule.base', 'Enabled users'), $members, Yii::t('CommunityInsightsModule.base', 'Now, whatever the period')),
                $this->kpi(Yii::t('CommunityInsightsModule.base', 'Active in the last 30 days'), $active['month'],
                    $active['month'] === null ? $this->waiting(Metrics::ACTIVE_MONTH) ?? Yii::t('CommunityInsightsModule.base', 'Not recorded for these days, or no longer kept')
                        : ($activeShare === null ? null : Yii::t('CommunityInsightsModule.base', '{percent}% of the users', ['percent' => min(100, $activeShare)]))),
                ...$participation['kpis'],
                ...$activation['kpis'],
                $created(Metrics::label(Metrics::USERS_NEW), static fn(string $a, string $b): int => $people->users($a, $b)),
                $created(Metrics::label(Metrics::CONTENT_NEW), static fn(string $a, string $b): int => $people->created('content', $a, $b)),
                $created(Metrics::label(Metrics::COMMENTS_NEW), static fn(string $a, string $b): int => $people->created('comment', $a, $b)),
                $created(Metrics::label(Metrics::LIKES_NEW), static fn(string $a, string $b): int => $people->created('like', $a, $b)),
            ],
            'charts' => [
                $activeChart,
                ...$participation['charts'],
                $this->chart('group-contributions', Yii::t('CommunityInsightsModule.base', 'Content, comments and likes'), 'line', $contributions),
                ...$activation['charts'],
            ],
            'tables' => [$table],
            'alerts' => array_slice([...$participation['alerts'], ...$activation['alerts']], 0, 1),
        ];
    }

    /**
     * The content to look at, for the page only (see ContentLists).
     *
     * @return array<int, array> tables
     */
    public function contentLists(): array
    {
        $columns = [
            Yii::t('CommunityInsightsModule.base', 'Content'),
            Yii::t('CommunityInsightsModule.base', 'Space'),
            Yii::t('CommunityInsightsModule.base', 'Published on'),
        ];
        $most = $this->table('content-answered', Yii::t('CommunityInsightsModule.base', 'Content with most answers'),
            [...$columns, Yii::t('CommunityInsightsModule.base', 'Comments'), Yii::t('CommunityInsightsModule.base', 'Likes')], ['text', 'text', 'date', 'count', 'count'], []);
        $none = $this->table('content-unanswered', Yii::t('CommunityInsightsModule.base', 'Content without answers'), $columns, ['text', 'text', 'date'], []);
        $most['note'] = Yii::t('CommunityInsightsModule.base', 'Published in the period, with the comments and likes of other users until now. Only the content you can open; not exported.');
        $most['empty'] = Yii::t('CommunityInsightsModule.base', 'No content of this period has an answer yet, among the content you can open.');
        $none['note'] = Yii::t('CommunityInsightsModule.base', 'Published in the period and nobody commented or liked it yet, the most recent first: a comment of yours can start the conversation. Only the content you can open; not exported.');
        $none['empty'] = Yii::t('CommunityInsightsModule.base', 'All the content of this period that you can open has an answer.');
        $lists = new ContentLists($this->series);
        try {
            $most = array_merge($most, $lists->mostAnswered());
            $none = array_merge($none, $lists->unanswered());
        } catch (\Throwable $e) {
            Yii::error($e, 'community-insights');
            $most['empty'] = $none['empty'] = Yii::t('CommunityInsightsModule.base', 'The figures cannot be read. The error was logged.');
        }

        return [$none, $most];
    }

    private function formatChange(string $metric, int $change): string
    {
        $formatted = Metrics::unit($metric) === Metrics::UNIT_BYTES
            ? Yii::$app->formatter->asShortSize(abs($change), 1)
            : Yii::$app->formatter->asInteger(abs($change));

        return ($change < 0 ? '−' : '+') . $formatted;
    }

    private function last(array $values): ?int
    {
        return $values === [] ? null : end($values);
    }

    /**
     * The users online now. An error here (e.g. sessions not readable)
     * shows "–" instead of breaking the page.
     *
     * @return array{sessions: int|null, users: int|null, active_users: int|null, guests: int|null}
     */
    private function liveCounts(): array
    {
        try {
            return (new Sampler($this->module))->count($this->now);
        } catch (\Throwable $e) {
            Yii::error($e, 'community-insights');

            return ['sessions' => null, 'users' => null, 'active_users' => null, 'guests' => null];
        }
    }
}
