<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\communityInsights\models\DailyValue;
use Yii;
use yii\db\Expression;
use yii\db\Query;

/**
 * Reads the daily values of a period and sums them up per day, week or
 * month, following the aggregation of each metric (Metrics::aggregation()).
 *
 * Totals are carried forward: the value of a period is the last value
 * stored on or before its last day. On a day with measured values the
 * dimensions without a value count as 0 (a content type whose last post was
 * deleted); rebuilt days only change the dimensions they have.
 */
class Series
{
    public const RANGE_30D = '30d';
    public const RANGE_90D = '90d';
    public const RANGE_1Y = '1y';
    public const RANGE_ALL = 'all';
    public const RANGES = [self::RANGE_30D, self::RANGE_90D, self::RANGE_1Y, self::RANGE_ALL];

    /** Earliest day of a custom period; older dates are moved here (HumHub is younger). */
    public const FIRST_DATE = '2010-01-01';
    /** Longest custom periods shown per day and per week, in days. */
    private const MAX_DAYS_BY_DAY = 92;
    private const MAX_DAYS_BY_WEEK = 731;

    /**
     * Days of recording a value looks back on, its own day included. On the
     * first days of the recording the value counts only the days there are: it
     * would grow by itself, as if the community did. See availableFrom().
     */
    private const WINDOWS = [
        Metrics::ACTIVE_WEEK => 7,
        Metrics::ACTIVE_MONTH => 30,
        Metrics::COHORT_ACTIVE => 30,
        Metrics::USERS_REACTIVATED => 31,
    ];

    public const STEP_DAY = 'day';
    public const STEP_WEEK = 'week';
    public const STEP_MONTH = 'month';

    /** One of RANGES, or the dates of a custom period (see customRange()). */
    public readonly string $range;
    public readonly string $step;
    public readonly string $from;
    public readonly string $to;
    /**
     * Last day of the period whose recorded flows and activity are complete:
     * yesterday, or the day before until the daily run has counted yesterday,
     * or the end of a period of the past. The days after it have no value yet:
     * a gap, and not 0.
     */
    public readonly string $lastComplete;
    /** Last day of the period that has ended, for what is read from the tables of HumHub. */
    public readonly string $lastEnded;
    /** The current day, whatever the period: for the figures that do not depend on it. */
    public readonly string $today;
    public readonly string $yesterday;

    /**
     * Figures that describe the days before them: unlike the state of the
     * platform, they are not carried forward over days without a value (cron
     * jobs stopped, nothing written) for more than MAX_CARRIED_DAYS: today,
     * and yesterday until its daily run.
     */
    private const NOT_CARRIED = [Metrics::ACTIVE_WEEK, Metrics::ACTIVE_MONTH, Metrics::COHORT_ACTIVE,
        Metrics::AUTHORS_CONCENTRATION, Metrics::AUTHORS_CONCENTRATION_CONTENT];
    private const MAX_CARRIED_DAYS = 2;

    /** @var array<int, array{start: string, end: string}> */
    private array $buckets;

    /** @var array<string, array> values already read, by metric and dimensions */
    private array $cache = [];

    /** @var array<string, string|null> first day of the metrics, already read */
    private array $firstDays = [];

    public function __construct(string $range = self::RANGE_30D, ?int $now = null)
    {
        $now ??= time();
        $custom = self::dates($range, $now);
        $this->range = match (true) {
            $custom !== null => self::customRange(...$custom),
            in_array($range, self::RANGES, true) => $range,
            default => self::RANGE_30D,
        };
        $this->today = date('Y-m-d', $now);
        $this->yesterday = date('Y-m-d', strtotime($this->today . ' -1 day'));
        $this->to = $custom[1] ?? $this->today;
        $this->lastEnded = min($this->to, $this->yesterday);
        $this->lastComplete = min($this->lastEnded, $this->lastRecorded());
        $this->from = $custom[0] ?? match ($this->range) {
            self::RANGE_90D => date('Y-m-d', strtotime($this->to . ' -89 days')),
            // From a Monday: a first week cut short would look like a drop.
            self::RANGE_1Y => date('Y-m-d', strtotime(date('Y-m-d', strtotime($this->to . ' -364 days')) . ' monday this week')),
            self::RANGE_ALL => $this->firstDay(),
            default => date('Y-m-d', strtotime($this->to . ' -29 days')),
        };
        $this->step = match (true) {
            $this->range === self::RANGE_1Y => self::STEP_WEEK,
            $this->range === self::RANGE_ALL => self::STEP_MONTH,
            $custom === null || $this->days() <= self::MAX_DAYS_BY_DAY => self::STEP_DAY,
            $this->days() <= self::MAX_DAYS_BY_WEEK => self::STEP_WEEK,
            default => self::STEP_MONTH,
        };
        $this->buckets = $this->makeBuckets();
    }

    /**
     * The range of a custom period, from the first to the last day included:
     * the text used in addresses, file names and in the console.
     */
    public static function customRange(string $from, string $to): string
    {
        return $from . '_' . $to;
    }

    /**
     * The first and the last day of a custom period: in order, and not after
     * today. Null when the range is not one, or its dates do not exist or
     * are all in the future.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function dates(string $range, ?int $now = null): ?array
    {
        if (!preg_match('/^(\d{4})-(\d\d)-(\d\d)_(\d{4})-(\d\d)-(\d\d)$/D', $range, $m)
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || !checkdate((int)$m[5], (int)$m[6], (int)$m[4])) {
            return null;
        }
        $days = explode('_', $range);
        sort($days);
        $from = max($days[0], self::FIRST_DATE);
        $to = min($days[1], date('Y-m-d', $now ?? time()));

        return $from <= $to ? [$from, $to] : null;
    }

    public static function isValid(string $range): bool
    {
        return in_array($range, self::RANGES, true) || self::dates($range) !== null;
    }

    /**
     * The range asked by a page: the dates of its form, when sent, or the range.
     */
    public static function requested(string $range, string $from, string $to): string
    {
        return $from === '' && $to === '' ? $range : self::customRange($from, $to);
    }

    public static function rangeLabel(string $range): string
    {
        $dates = self::dates($range);
        if ($dates === null) {
            return self::rangeLabels()[$range] ?? $range;
        }

        return implode(' – ', array_map(static fn(string $day) => Yii::$app->formatter->asDate($day, 'medium'), array_unique($dates)));
    }

    /**
     * Name of the period, for the figures that refer to it.
     */
    public function label(): string
    {
        return self::rangeLabel($this->range);
    }

    /**
     * Days of the period, the first and the last included.
     */
    public function days(): int
    {
        return (int)(new \DateTimeImmutable($this->from))->diff(new \DateTimeImmutable($this->to))->days + 1;
    }

    /**
     * Index of the week or month not ended yet, whose sums, peaks and
     * averages still grow; -1 when there is none.
     */
    public function incomplete(): int
    {
        return $this->step === self::STEP_DAY || $this->to < $this->today ? -1 : count($this->buckets) - 1;
    }

    /**
     * False when no day of the period has ended (a custom period of today
     * only): what is counted by day is not known yet, and not 0.
     */
    public function isStarted(): bool
    {
        return $this->from <= $this->lastComplete;
    }

    /**
     * Why a chart of a custom period is empty: the days chosen, and not the
     * recording. Null for the other periods.
     */
    public function noData(): ?string
    {
        if (self::dates($this->range) === null) {
            return null;
        }

        return $this->isStarted()
            ? Yii::t('CommunityInsightsModule.base', 'No data for this period.')
            : Yii::t('CommunityInsightsModule.base', 'A day is counted by the first daily run after it has ended: the new users, content and the like of this period are not there yet.');
    }

    /**
     * What to know to read a custom period.
     *
     * @return string[]
     */
    public function notes(): array
    {
        $notes = [];
        if (self::dates($this->range) === null) {
            return $notes;
        }
        if (!$this->isStarted()) {
            $notes[] = $this->noData();
        }
        if ($this->to < $this->today) {
            $notes[] = Yii::t('CommunityInsightsModule.base', 'A period of the past: the totals are the ones of its last day. What is read now (users online, members, the tables that say so) does not depend on the period.');
        }
        if ($this->step !== self::STEP_DAY) {
            $notes[] = $this->step === self::STEP_WEEK
                ? Yii::t('CommunityInsightsModule.base', 'One point per week: the first and the last can be shorter, because the period starts and ends on the days chosen.')
                : Yii::t('CommunityInsightsModule.base', 'One point per month: the first and the last can be shorter, because the period starts and ends on the days chosen.');
        }

        return $notes;
    }

    /**
     * The day the module started recording (setting "firstDay", shown as
     * "Recording since" in the Settings tab): everything before it is either
     * rebuilt or absent. Null when the recording has not started yet.
     */
    public function firstMeasuredDay(): ?string
    {
        $module = Yii::$app->getModule('community-insights');
        $day = $module?->settings->get('firstDay');

        return is_string($day) && $day !== '' ? $day : null;
    }

    /**
     * First day whose value of a metric had all its days recorded; null when
     * the metric does not look back, or nothing is recorded yet. The values
     * stored before are left out.
     */
    public function availableFrom(string $metric): ?string
    {
        $first = isset(self::WINDOWS[$metric]) ? $this->firstMeasuredDay() : null;

        return $first === null ? null : date('Y-m-d', strtotime($first . ' +' . (self::WINDOWS[$metric] - 1) . ' days'));
    }

    /**
     * Days of recording a metric needs for its first value.
     */
    public function daysNeeded(string $metric): int
    {
        return self::WINDOWS[$metric] ?? 1;
    }

    public static function rangeLabels(): array
    {
        return [
            self::RANGE_30D => Yii::t('CommunityInsightsModule.base', 'Last 30 days'),
            self::RANGE_90D => Yii::t('CommunityInsightsModule.base', 'Last 90 days'),
            self::RANGE_1Y => Yii::t('CommunityInsightsModule.base', 'Last 12 months'),
            self::RANGE_ALL => Yii::t('CommunityInsightsModule.base', 'Since the start'),
        ];
    }

    /**
     * @return array<int, array{start: string, end: string}>
     */
    public function buckets(): array
    {
        return $this->buckets;
    }

    /**
     * The first day of the period of a date, in SQL, to count per period in
     * the database: weeks from Monday. See periodStart().
     */
    public function periodOf(string $column): Expression
    {
        return new Expression(match ($this->step) {
            self::STEP_WEEK => "DATE($column) - INTERVAL WEEKDAY($column) DAY",
            self::STEP_MONTH => "DATE($column) - INTERVAL (DAYOFMONTH($column) - 1) DAY",
            default => "DATE($column)",
        });
    }

    /**
     * The key in keys() of a day of periodOf(): the first period of a custom
     * one starts on the day chosen, not on the Monday or the 1st before it.
     */
    public function periodStart(string $day): string
    {
        return max($day, $this->buckets[0]['start']);
    }

    /**
     * First day of each period (Y-m-d), the key of the period in exports.
     *
     * @return string[]
     */
    public function keys(): array
    {
        return array_column($this->buckets, 'start');
    }

    /**
     * Short localized labels of the periods, for the charts.
     *
     * @return string[]
     */
    public function labels(): array
    {
        $formatter = Yii::$app->formatter;
        $pattern = match ($this->step) {
            self::STEP_MONTH => 'MMM yyyy',
            self::STEP_WEEK => 'd MMM yy',
            // A custom period of another year says which.
            default => substr($this->to, 0, 4) === substr($this->today, 0, 4) ? 'd MMM' : 'd MMM yy',
        };

        return array_map(static fn(array $bucket) => $formatter->asDate($bucket['start'], $pattern), $this->buckets);
    }

    /**
     * The values of a metric per period, per dimension.
     *
     * @param string[]|null $dimensions only these dimensions; null: all
     * @return array<string, array{values: array<int, int|null>, rebuilt: array<int, bool>}> dimension => series
     */
    public function get(string $metric, ?array $dimensions = null): array
    {
        // A page reads the same metric several times (tiles, charts, tables).
        $key = $metric . '|' . ($dimensions === null ? '*' : json_encode($dimensions));

        return $this->cache[$key] ??= $this->read($metric, $dimensions);
    }

    /**
     * @param string[]|null $dimensions
     */
    private function read(string $metric, ?array $dimensions): array
    {
        $aggregation = Metrics::aggregation($metric);
        // An average needs every dimension: a day with values only of the
        // others is a zero of this one.
        $average = $aggregation === Metrics::AGG_AVG;
        $byDay = $this->rows($metric, $average ? null : $dimensions, $this->from, $this->to, $aggregation === Metrics::AGG_LAST);
        $result = [];
        foreach ($byDay as $rows) {
            foreach (array_keys($rows) as $dimension) {
                $result[(string)$dimension] = ['values' => [], 'rebuilt' => []];
            }
        }
        foreach ($dimensions ?? [] as $dimension) {
            $result[$dimension] = ['values' => [], 'rebuilt' => []];
        }
        if ($average && $dimensions !== null) {
            $result = array_intersect_key($result, array_flip($dimensions));
        }

        return $aggregation === Metrics::AGG_LAST
            ? $this->carryForward($byDay, $result, $this->buckets, in_array($metric, self::NOT_CARRIED, true))
            : $this->aggregate($byDay, $result, $metric);
    }

    /**
     * The stored values of a metric from $from to $to. For a total
     * ($carried) also the ones before $from it is carried forward from:
     * from the last measured day (complete, see carryForward()), or from the
     * start when only rebuilt values come before.
     *
     * @param string[]|null $dimensions
     * @return array<string, array<string, array{0: int, 1: bool}>> day => dimension => value, rebuilt
     */
    private function rows(string $metric, ?array $dimensions, string $from, string $to, bool $carried): array
    {
        if ($carried) {
            $start = (new Query())
                ->from(DailyValue::tableName())
                ->where(['metric' => $metric, 'source' => DailyValue::SOURCE_MEASURED])
                ->andWhere(['<', 'day', $from])
                ->andFilterWhere(['dimension' => $dimensions])
                ->max('day');
            $from = is_string($start) ? $start : null;
        }
        $query = (new Query())
            ->select(['day', 'dimension', 'value', 'source'])
            ->from(DailyValue::tableName())
            ->where(['metric' => $metric])
            ->andWhere(['<=', 'day', $to])
            ->andFilterWhere(['>=', 'day', $from])
            ->andFilterWhere(['>=', 'day', $this->availableFrom($metric)])
            ->andFilterWhere(['dimension' => $dimensions])
            ->orderBy(['day' => SORT_ASC]);
        $byDay = [];
        foreach ($query->each(2000) as $row) {
            $byDay[$row['day']][$row['dimension']] = [(int)$row['value'], (int)$row['source'] === DailyValue::SOURCE_REBUILT];
        }

        return $byDay;
    }

    /**
     * A total at the end of a day, summed over its dimensions. Before its
     * first value it is 0 when the history was rebuilt (nothing existed
     * yet) and null when it starts with a measure (what was there before is
     * unknown).
     */
    public function totalAt(string $metric, string $day): ?int
    {
        $byDay = $this->rows($metric, null, $day, $day, true);
        if ($byDay === []) {
            $first = (new Query())->select('source')->from(DailyValue::tableName())
                ->where(['metric' => $metric])->orderBy(['day' => SORT_ASC])->limit(1)->scalar();

            return $first !== false && (int)$first === DailyValue::SOURCE_REBUILT ? 0 : null;
        }
        $result = [];
        foreach ($byDay as $rows) {
            foreach (array_keys($rows) as $dimension) {
                $result[(string)$dimension] = ['values' => [], 'rebuilt' => []];
            }
        }

        return self::add($this->carryForward($byDay, $result, [['start' => $day, 'end' => $day]]), 1)['values'][0];
    }

    /**
     * The last day counted by the daily run (setting "lastCompletedDay").
     * Before the first one nothing after the installation is; without any
     * trace of a run (only a rebuilt history) up to yesterday.
     */
    private function lastRecorded(): string
    {
        $day = Yii::$app->getModule('community-insights')?->settings->get('lastCompletedDay');
        if (is_string($day) && $day !== '') {
            return $day;
        }

        return $this->firstMeasuredDay() === $this->yesterday ? date('Y-m-d', strtotime($this->yesterday . ' -1 day')) : $this->yesterday;
    }

    /**
     * The days that have ended and are not counted yet: until the daily run,
     * yesterday.
     */
    public function pendingNote(): ?string
    {
        if ($this->lastComplete === $this->lastEnded || $this->firstMeasuredDay() === null || !$this->isStarted()) {
            return null;
        }

        return Yii::t('CommunityInsightsModule.base', 'The daily figures are counted up to {date}: the next daily run adds the days after it.',
            ['date' => Yii::$app->formatter->asDate($this->lastComplete, 'medium')]);
    }

    /**
     * The total of a flow over the same number of days just before the
     * period, up to the last complete day; null when the metric starts later
     * or the period has no before. Like totalAt(), nothing is missing before
     * the first day of a rebuilt history: nothing existed yet.
     */
    public function totalBefore(string $metric): ?int
    {
        if ($this->range === self::RANGE_ALL || !$this->isStarted()) {
            return null;
        }
        $from = $this->daysBefore($this->lastComplete)[0];
        $first = $this->firstDayOf($metric);
        if ($first === null || $first >= $this->from || ($first > $from && $this->totalAt($metric, date('Y-m-d', strtotime($first . ' -1 day'))) !== 0)) {
            return null;
        }

        return (int)(new Query())->from(DailyValue::tableName())
            ->where(['metric' => $metric])
            ->andWhere(['>=', 'day', $from])
            ->andWhere(['<', 'day', $this->from])
            ->sum('value');
    }

    /**
     * The days just before the period, as many as the ones from its start to
     * the day given.
     *
     * @return array{0: string, 1: string} first and last
     */
    public function daysBefore(string $last): array
    {
        $days = (int)(new \DateTimeImmutable($this->from))->diff(new \DateTimeImmutable($last))->days + 1;

        return [date('Y-m-d', strtotime($this->from . ' -' . $days . ' days')), date('Y-m-d', strtotime($this->from . ' -1 day'))];
    }

    /**
     * The averages of several metrics over the complete days that have all of
     * them, in the last 30 days of the period; null when there is none. One
     * day alone would tell its weekday more than the community.
     *
     * @param string[] $metrics metrics without dimensions
     * @return array<string, float>|null metric => average
     */
    public function averages(array $metrics): ?array
    {
        $rows = (new Query())
            ->select(['day', 'metric', 'value'])
            ->from(DailyValue::tableName())
            ->where(['metric' => $metrics, 'dimension' => ''])
            ->andWhere(['between', 'day', date('Y-m-d', strtotime($this->lastComplete . ' -29 days')), $this->lastComplete])
            ->orderBy(['day' => SORT_DESC])
            ->all();
        $byDay = [];
        foreach ($rows as $row) {
            if ($row['day'] < (string)$this->availableFrom($row['metric'])) {
                continue;
            }
            $byDay[$row['day']][$row['metric']] = (int)$row['value'];
        }
        $byDay = array_filter($byDay, static fn(array $values) => count($values) === count($metrics));
        if ($byDay === []) {
            return null;
        }
        $averages = [];
        foreach ($metrics as $metric) {
            $averages[$metric] = array_sum(array_column($byDay, $metric)) / count($byDay);
        }

        return $averages;
    }

    /**
     * The values of a metric per period, summed over its dimensions.
     *
     * @param string[]|null $dimensions
     * @return array{values: array<int, int|null>, rebuilt: array<int, bool>}
     */
    public function sum(string $metric, ?array $dimensions = null): array
    {
        $series = $this->get($metric, $dimensions);
        if ($series === []) {
            // Nothing in the period: zeros for a flow recorded before it.
            $series = $this->aggregate([], ['' => ['values' => [], 'rebuilt' => []]], $metric);
        }

        return self::add($series, count($this->buckets));
    }

    /**
     * The last value of a metric, summed over its dimensions (the value of
     * the last period).
     */
    public function latest(string $metric, ?array $dimensions = null): ?int
    {
        $values = $this->sum($metric, $dimensions)['values'];

        return $values === [] ? null : end($values);
    }

    /**
     * The last value recorded in the period for a metric without dimensions,
     * and its day: for a tile whose last day has none (cron jobs stopped).
     *
     * @return array{day: string, value: int}|null
     */
    public function lastRecordedValue(string $metric): ?array
    {
        $row = (new Query())->select(['day', 'value'])->from(DailyValue::tableName())
            ->where(['metric' => $metric, 'dimension' => ''])
            ->andWhere(['between', 'day', max($this->from, (string)$this->availableFrom($metric)), $this->to])
            ->orderBy(['day' => SORT_DESC])->limit(1)->one();

        return $row === false ? null : ['day' => (string)$row['day'], 'value' => (int)$row['value']];
    }

    /**
     * The total of a flow over the whole period; null when none of its days
     * has ended.
     */
    public function total(string $metric, ?array $dimensions = null): ?int
    {
        if (!$this->isStarted()) {
            return null;
        }

        return (int)array_sum(array_filter($this->sum($metric, $dimensions)['values'], 'is_int'));
    }

    /**
     * Adds up several series period by period: null + null = null.
     *
     * @param array<string, array{values: array<int, int|null>, rebuilt: array<int, bool>}> $series
     * @return array{values: array<int, int|null>, rebuilt: array<int, bool>}
     */
    public static function add(array $series, int $length): array
    {
        $values = array_fill(0, $length, null);
        $rebuilt = array_fill(0, $length, false);
        foreach ($series as $one) {
            foreach ($one['values'] as $i => $value) {
                if ($value !== null) {
                    $values[$i] = ($values[$i] ?? 0) + $value;
                }
                $rebuilt[$i] = $rebuilt[$i] || ($one['rebuilt'][$i] ?? false);
            }
        }

        return ['values' => $values, 'rebuilt' => $rebuilt];
    }

    /**
     * @param array<string, array<string, array{0: int, 1: bool}>> $byDay
     * @param array<string, array{values: array, rebuilt: array}> $result
     * @param array<int, array{start: string, end: string}> $buckets
     * @param bool $expire only values of the period of the point, or a few days old (NOT_CARRIED)
     */
    private function carryForward(array $byDay, array $result, array $buckets, bool $expire = false): array
    {
        $current = [];
        $last = '';
        $days = array_keys($byDay);
        $d = 0;
        foreach ($buckets as $bucket) {
            while ($d < count($days) && $days[$d] <= $bucket['end']) {
                $rows = $byDay[$days[$d]];
                $measured = array_filter($rows, static fn(array $row) => !$row[1]) !== [];
                if ($measured) {
                    // A measured day is complete: what it does not list is 0.
                    foreach (array_keys($result) as $dimension) {
                        $current[$dimension] = $rows[$dimension] ?? [0, false];
                    }
                } else {
                    $current = array_replace($current, $rows);
                }
                $last = $days[$d];
                $d++;
            }
            if ($expire && $last < min($bucket['start'], date('Y-m-d', strtotime($bucket['end'] . ' -' . self::MAX_CARRIED_DAYS . ' days')))) {
                $current = [];
            }
            foreach (array_keys($result) as $dimension) {
                $result[$dimension]['values'][] = isset($current[$dimension]) ? $current[$dimension][0] : null;
                $result[$dimension]['rebuilt'][] = isset($current[$dimension]) && $current[$dimension][1];
            }
        }

        return $result;
    }

    /**
     * @param array<string, array<string, array{0: int, 1: bool}>> $byDay
     * @param array<string, array{values: array, rebuilt: array}> $result
     */
    private function aggregate(array $byDay, array $result, string $metric): array
    {
        // Flows start on the first day with any value of the metric, also
        // before the period, and end with the last complete day: periods
        // outside have no value, the ones inside without rows are 0.
        $aggregation = Metrics::aggregation($metric);
        // The senders are stored like a flow: no row on a day without any.
        $flow = $aggregation === Metrics::AGG_SUM || $metric === Metrics::MESSAGES_SENDERS;
        $average = $aggregation === Metrics::AGG_AVG;
        $first = $flow ? $this->firstDayOf($metric) : null;
        // A 0 of a day before the recording is rebuilt as the other values: it has no row.
        $measured = $this->firstMeasuredDay() ?? '9999-12-31';
        // Dimensions with a value in the period: the others stay unknown.
        $seen = $byDay === [] ? [] : array_replace(...array_values($byDay));
        foreach ($this->buckets as $bucket) {
            $inBucket = array_filter($byDay, static fn(string $day) => $day >= $bucket['start'] && $day <= $bucket['end'], ARRAY_FILTER_USE_KEY);
            $covered = $first !== null && $bucket['end'] >= $first && $bucket['start'] <= $this->lastComplete;
            // Days an average is made over, the ones with 0 included.
            $days = $covered
                ? (int)round((strtotime(min($bucket['end'], $this->lastComplete)) - strtotime(max($bucket['start'], $first))) / 86400) + 1
                : count($inBucket);
            foreach (array_keys($result) as $dimension) {
                $values = [];
                $rebuilt = false;
                foreach ($inBucket as $rows) {
                    if (isset($rows[$dimension])) {
                        $values[] = $rows[$dimension][0];
                        $rebuilt = $rebuilt || $rows[$dimension][1];
                    }
                }
                $value = match (true) {
                    // Another device, browser... has a value on these days: a zero, not a gap.
                    $values === [] => ($flow && $covered) || ($average && $inBucket !== [] && isset($seen[$dimension])) ? 0 : null,
                    $aggregation === Metrics::AGG_SUM => array_sum($values),
                    $aggregation === Metrics::AGG_MAX => max($values),
                    default => (int)round(array_sum($values) / max($days, count($values))),
                };
                $result[$dimension]['values'][] = $value;
                $result[$dimension]['rebuilt'][] = $rebuilt || ($values === [] && $flow && $covered && $bucket['start'] < $measured);
            }
        }

        return $result;
    }

    /**
     * @return array<int, array{start: string, end: string}>
     */
    private function makeBuckets(): array
    {
        $buckets = [];
        $start = match ($this->step) {
            // Weeks start on Monday, months on the 1st.
            self::STEP_WEEK => date('Y-m-d', strtotime($this->from . ' monday this week')),
            self::STEP_MONTH => substr($this->from, 0, 8) . '01',
            default => $this->from,
        };
        while ($start <= $this->to) {
            $next = match ($this->step) {
                self::STEP_WEEK => date('Y-m-d', strtotime($start . ' +7 days')),
                self::STEP_MONTH => date('Y-m-d', strtotime($start . ' first day of next month')),
                default => date('Y-m-d', strtotime($start . ' +1 day')),
            };
            $buckets[] = ['start' => $start, 'end' => min($this->to, date('Y-m-d', strtotime($next . ' -1 day')))];
            $start = $next;
        }
        // The days chosen, not the week or month they are in.
        if (self::dates($this->range) !== null) {
            $buckets[0]['start'] = $this->from;
        }

        return $buckets;
    }

    /**
     * First day with a value of a metric, whatever the period.
     */
    private function firstDayOf(string $metric): ?string
    {
        if (!array_key_exists($metric, $this->firstDays)) {
            $first = (new Query())->from(DailyValue::tableName())->where(['metric' => $metric])->min('day');
            $this->firstDays[$metric] = is_string($first) ? max($first, (string)$this->availableFrom($metric)) : null;
        }

        return $this->firstDays[$metric];
    }

    /**
     * First day with a value, for the whole history; a year back when there
     * is none yet.
     */
    private function firstDay(): string
    {
        $first = (new Query())->from(DailyValue::tableName())->min('day');

        return is_string($first) && $first < $this->to ? $first : date('Y-m-d', strtotime($this->to . ' -364 days'));
    }
}
