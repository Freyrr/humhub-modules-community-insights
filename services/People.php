<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\communityInsights\models\ActiveDay;
use humhub\modules\content\models\Content;
use humhub\modules\user\models\User;
use Yii;
use yii\db\Expression;
use yii\db\Query;

/**
 * Who takes part, read from the tables of HumHub: who writes and who only
 * likes, how many of the new users start to write, and the same figures for
 * the members of one group of users.
 *
 * Read when asked and not recorded: the dates are all there, also for the
 * past, and the groups are the ones of now. What was deleted is not counted.
 * Only numbers leave this class, never who.
 */
class People
{
    /** Days a new user has to start. */
    public const DAYS = 7;

    /** A smaller group would tell what single persons do. */
    public const MIN_GROUP = 5;

    public const WROTE = 'wrote';
    public const REACTED = 'reacted';
    public const NOTHING = 'nothing';

    /**
     * @param int|null $group only the members of this group of HumHub
     */
    public function __construct(private readonly Series $series, private readonly ?int $group = null)
    {
    }

    /**
     * The groups that can be chosen, by name.
     *
     * @return array<int, string> id => name
     */
    public static function groups(): array
    {
        $rows = (new Query())
            ->select(['g.id', 'g.name', 'n' => 'COUNT(*)'])
            ->from(['g' => 'group'])
            ->innerJoin(['m' => 'group_user'], 'm.group_id = g.id')
            ->innerJoin(['u' => 'user'], 'u.id = m.user_id')
            ->where(['u.status' => User::STATUS_ENABLED])
            ->groupBy(['g.id', 'g.name'])
            ->having(['>=', 'COUNT(*)', self::MIN_GROUP])
            ->orderBy(['g.name' => SORT_ASC])
            ->all();
        $groups = [];
        foreach ($rows as $row) {
            $groups[(int)$row['id']] = (string)$row['name'];
        }

        return $groups;
    }

    /**
     * One row per group: members, users active and in the period users who
     * wrote, content, comments and likes. A user of two groups counts in both.
     *
     * @return array<int, array{0: string, 1: int, 2: int|null, 3: int, 4: int, 5: int, 6: int}>
     */
    public function byGroup(int $keptDays): array
    {
        $names = self::groups();
        if ($names === []) {
            return [];
        }
        $read = fn(Query $query, string $column, string $count): array => array_map('intval', array_column($query
            ->innerJoin(['m' => 'group_user'], 'm.user_id = ' . $column)
            ->andWhere(['m.group_id' => array_keys($names)])
            ->select(['id' => 'm.group_id', 'n' => $count])->groupBy('m.group_id')->all(), 'n', 'id'));

        return ReadCache::get(['community-insights.groups', $this->series->range, $this->series->from, $this->series->lastEnded, $names], function () use ($names, $read, $keptDays): array {
            $members = $read((new Query())->from(['u' => 'user'])->where(['u.status' => User::STATUS_ENABLED]), 'u.id', 'COUNT(*)');
            $active = $this->lastDaysFrom() < $this->activeFrom($keptDays) ? null
                : $read($this->activeDays($this->lastDaysFrom()), 'x.user_id', 'COUNT(DISTINCT x.user_id)');
            $created = fn(string $table) => $this->createdQuery($table, $this->series->from, $this->series->lastEnded);
            $authors = $created('content')->select(['user' => 'x.created_by'])->union($created('comment')->select(['user' => 'x.created_by']));
            $writers = $read((new Query())->from(['t' => $authors]), 't.user', 'COUNT(*)');
            $counts = array_map(static fn(string $table) => $read($created($table), 'x.created_by', 'COUNT(*)'), ['content', 'comment', 'like']);
            $rows = [];
            foreach ($names as $id => $name) {
                $rows[] = [$name, $members[$id] ?? 0, $active === null ? null : $active[$id] ?? 0, $writers[$id] ?? 0,
                    $counts[0][$id] ?? 0, $counts[1][$id] ?? 0, $counts[2][$id] ?? 0];
            }

            return $rows;
        });
    }

    /**
     * Users who wrote content or comments, and the other ones who liked
     * something: per period, each user once, and in the last 30 days.
     *
     * @return array{periods: array<string, array<int, int|null>>, last: array<string, int>}
     */
    public function participation(): array
    {
        $key = ['community-insights.participation', $this->group ?? 0, $this->series->range, $this->series->from, $this->series->lastEnded];

        return ReadCache::get($key, function (): array {
            $writes = ['content', 'comment'];
            $wrote = $this->participants($writes, $this->series->from, true);
            $all = $this->participants([...$writes, 'like'], $this->series->from, true);
            $periods = [self::WROTE => [], self::REACTED => []];
            foreach ($this->series->buckets() as $bucket) {
                $ended = $bucket['start'] <= $this->series->lastEnded;
                $writers = $wrote[$bucket['start']] ?? 0;
                $periods[self::WROTE][] = $ended ? $writers : null;
                $periods[self::REACTED][] = $ended ? ($all[$bucket['start']] ?? 0) - $writers : null;
            }
            $from = $this->lastDaysFrom();
            $writers = $this->participants($writes, $from, false)[''] ?? 0;
            $everyone = $this->participants([...$writes, 'like'], $from, false)[''] ?? 0;

            return ['periods' => $periods, 'last' => [
                self::WROTE => $writers,
                self::REACTED => $everyone - $writers,
            ]];
        });
    }

    /**
     * What the users who registered in the period did in their first DAYS
     * days. The most recent ones are left out until those days have passed.
     *
     * @return array{total: int, wrote: int, periods: array<string, array<int, int|null>>}
     */
    public function activation(): array
    {
        $last = $this->activationLastDay();

        return ReadCache::get(['community-insights.activation', $this->group ?? 0, $this->series->range, $this->series->from, $last], function () use ($last): array {
            $did = static fn(string $table) => (new Query())
                ->select(new Expression('1'))
                ->from(['a' => $table])
                ->where('a.created_by = u.id AND a.created_at >= u.created_at')
                ->andWhere(new Expression('a.created_at < u.created_at + INTERVAL ' . self::DAYS . ' DAY'));
            $users = (new Query())
                ->from(['u' => 'user'])
                ->where(['u.status' => User::STATUS_ENABLED])
                ->andWhere(['>=', 'u.created_at', $this->series->from])
                ->andWhere(['<', 'u.created_at', self::next($last)]);
            $this->only($users, 'u.id');
            $wrote = ['or', ['exists', $did('content')->andWhere(['a.state' => Content::STATE_PUBLISHED])], ['exists', $did('comment')]];
            $counts = [
                self::WROTE => (clone $users)->andWhere($wrote),
                self::REACTED => (clone $users)->andWhere(['not', $wrote])->andWhere(['exists', $did('like')]),
                self::NOTHING => (clone $users)->andWhere(['not', $wrote])->andWhere(['not', ['exists', $did('like')]]),
            ];
            $buckets = $this->series->buckets();
            $periods = [];
            $sums = [];
            foreach ($counts as $kind => $query) {
                $rows = $query->select(['period' => $this->series->periodOf('u.created_at'), 'n' => 'COUNT(*)'])->groupBy('period')->all();
                $byPeriod = $this->byPeriod($rows);
                $sums[$kind] = array_sum($byPeriod);
                $periods[$kind] = array_map(static fn(array $bucket) => $bucket['end'] <= $last ? $byPeriod[$bucket['start']] ?? 0 : null, $buckets);
            }

            return ['total' => array_sum($sums), 'wrote' => $sums[self::WROTE], 'periods' => $periods];
        });
    }

    private function activationLastDay(): string
    {
        return min($this->series->to, date('Y-m-d', strtotime($this->series->today . ' -' . (self::DAYS + 1) . ' days')));
    }

    /**
     * Enabled users, all of them or the ones who registered in the days given.
     */
    public function users(?string $from = null, ?string $to = null): int
    {
        $query = (new Query())->from(['u' => 'user'])->where(['u.status' => User::STATUS_ENABLED]);
        if ($from !== null && $to !== null) {
            $query->andWhere(['>=', 'u.created_at', $from])->andWhere(['<', 'u.created_at', self::next($to)]);
        }

        return (int)$this->only($query, 'u.id')->count();
    }

    /**
     * Published content, comments or likes of the days given.
     */
    public function created(string $table, string $from, string $to): int
    {
        return (int)$this->createdQuery($table, $from, $to)->count();
    }

    /**
     * The same per period of the series.
     *
     * @return array<int, int|null>
     */
    public function createdPerPeriod(string $table): array
    {
        $rows = $this->createdQuery($table, $this->series->from, $this->series->lastEnded)
            ->select(['period' => $this->series->periodOf('x.created_at'), 'n' => 'COUNT(*)'])->groupBy('period')->all();
        $byPeriod = $this->byPeriod($rows);

        return array_map(fn(array $bucket) => $bucket['start'] <= $this->series->lastEnded ? $byPeriod[$bucket['start']] ?? 0 : null, $this->series->buckets());
    }

    /**
     * Different users with a request, per period and in the last 30 days, and
     * the average per day of those days. Only for the days still kept (see
     * Module::$activeDayRetentionDays) and since the recording: null before.
     *
     * @return array{periods: array<int, int|null>, month: int|null, day: float|null}
     */
    public function active(int $keptDays): array
    {
        $first = $this->activeFrom($keptDays);
        $query = $this->activeDays($this->series->from);
        $rows = $this->only($query, 'x.user_id')
            ->select(['period' => $this->series->periodOf('x.day'), 'n' => 'COUNT(DISTINCT x.user_id)'])->groupBy('period')->all();
        $byPeriod = $this->byPeriod($rows);
        $periods = array_map(fn(array $bucket) => $bucket['start'] <= $this->series->lastEnded && $bucket['start'] >= $first
            ? $byPeriod[$bucket['start']] ?? 0 : null, $this->series->buckets());

        $from = $this->lastDaysFrom();
        if ($from < $first) {
            return ['periods' => $periods, 'month' => null, 'day' => null];
        }
        $query = $this->activeDays($from);
        $row = $this->only($query, 'x.user_id')->select(['users' => 'COUNT(DISTINCT x.user_id)', 'n' => 'COUNT(*)'])->one();

        return ['periods' => $periods, 'month' => (int)$row['users'], 'day' => (int)$row['n'] / 30];
    }

    /**
     * The active days of the users enabled now, the ones users() counts:
     * the active users are never more than the members.
     */
    private function activeDays(string $from): Query
    {
        return (new Query())
            ->from(['x' => ActiveDay::tableName()])
            ->innerJoin(['u' => 'user'], 'u.id = x.user_id')
            ->where(['between', 'x.day', $from, $this->series->lastEnded])
            ->andWhere(['u.status' => User::STATUS_ENABLED]);
    }

    /**
     * First day whose active users are all recorded and still kept; after
     * today when nothing is recorded yet.
     */
    private function activeFrom(int $keptDays): string
    {
        return max($this->series->firstMeasuredDay() ?? '9999-12-31', date('Y-m-d', strtotime($this->series->today . ' -' . $keptDays . ' days')));
    }

    /**
     * First of the last 30 days ended.
     */
    private function lastDaysFrom(): string
    {
        return date('Y-m-d', strtotime($this->series->lastEnded . ' -29 days'));
    }

    /**
     * How many different users created something in the tables. Counted by
     * the database: on a large platform there is a row per user and period.
     *
     * @param string[] $tables
     * @param bool $perPeriod the users of each period, or of all the days in ''
     * @return array<string, int> first day of the period => users
     */
    private function participants(array $tables, string $from, bool $perPeriod): array
    {
        $users = null;
        foreach ($tables as $table) {
            $query = $this->createdQuery($table, $from, $this->series->lastEnded)
                ->andWhere(['IS NOT', 'x.created_by', null])
                ->select(['period' => $perPeriod ? $this->series->periodOf('x.created_at') : new Expression("''"), 'user' => 'x.created_by'])
                ->distinct();
            // A union without ALL: each user once per period.
            $users = $users === null ? $query : $users->union($query);
        }

        return $this->byPeriod((new Query())->select(['period', 'n' => 'COUNT(*)'])->from(['t' => $users])->groupBy('period')->all());
    }

    private function createdQuery(string $table, string $from, string $to): Query
    {
        $query = (new Query())->from(['x' => $table])->where(['>=', 'x.created_at', $from])->andWhere(['<', 'x.created_at', self::next($to)]);
        if ($table === 'content') {
            $query->andWhere(['x.state' => Content::STATE_PUBLISHED]);
        }

        return $this->only($query, 'x.created_by');
    }

    private function only(Query $query, string $column): Query
    {
        return $this->group === null ? $query
            : $query->andWhere([$column => (new Query())->select('user_id')->from('group_user')->where(['group_id' => $this->group])]);
    }

    /**
     * The queries call the period "period", never "day": GROUP BY takes the
     * column of a table before an alias of the same name, and the table of the
     * active users has a column "day".
     *
     * @param array<int, array{period: string, n: int|string}> $rows
     * @return array<string, int> first day of the period of the series => sum
     */
    private function byPeriod(array $rows): array
    {
        $values = [];
        foreach ($rows as $row) {
            $start = $row['period'] === '' ? '' : $this->series->periodStart((string)$row['period']);
            $values[$start] = ($values[$start] ?? 0) + (int)$row['n'];
        }

        return $values;
    }

    private static function next(string $day): string
    {
        return date('Y-m-d', strtotime($day . ' +1 day'));
    }
}
