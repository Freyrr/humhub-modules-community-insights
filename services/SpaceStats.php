<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\admin\permissions\ManageSpaces;
use humhub\modules\content\models\Content;
use humhub\modules\space\models\Membership;
use humhub\modules\space\models\Space;
use humhub\modules\user\components\PermissionManager;
use Yii;
use yii\db\Query;
use yii\helpers\Url;

/**
 * Figures of each space: members, content, comments, likes and authors in
 * the period. They are read at the moment from the tables of HumHub (one
 * query per figure, bounded by the period), not recorded every day: the
 * table of the module does not grow with the number of spaces. Like the
 * rebuilt history, what was deleted and the members who left are missing.
 */
class SpaceStats
{
    /** Spaces listed at most in the table of the Spaces tab. */
    public const MAX_SPACES = 100;

    /** Spaces to follow: days compared (with as many before), and age below which a space is new. */
    public const FOLLOW_DAYS = 30;
    /** Activity before under which a drop says nothing: 1 after 3 is chance. */
    public const FOLLOW_MIN_ACTIVITY = 10;

    /** Why a space is to follow. */
    public const FOLLOW_NEVER = 'never';
    public const FOLLOW_SILENT = 'silent';
    public const FOLLOW_DECLINING = 'declining';

    public function __construct(private readonly Series $series)
    {
    }

    /**
     * One row per space, the most active first: name, members now, new
     * members, content, comments, likes and authors of the period.
     *
     * Only the spaces the current user can see, as HumHub decides it: a
     * private space is listed for its members and for who may manage
     * spaces. $allSpaces lists every space whoever asks (the console).
     *
     * @return array{rows: array<int, array>, links: array<int, string>, total: int}
     */
    public function ranking(bool $allSpaces = false): array
    {
        // Per period and day.
        $spaces = $this->cached(['community-insights.space-activity', $this->series->range, $this->series->from, $this->series->lastComplete],
            fn(): array => $this->readActivityBySpace());

        return $this->listed($spaces, $allSpaces, $this->series->range);
    }

    /**
     * The spaces that may need somebody's attention: active spaces, not
     * created in the last 30 days, where nothing was published for 30 days
     * (or ever), or whose activity (content, comments and likes) of the last
     * 30 days is half of the 30 days before or less. Whatever the period of
     * the page. The ones that lost most first.
     *
     * Same visibility as ranking().
     *
     * @return array{rows: array<int, array>, links: array<int, string>, total: int} rows: name, FOLLOW_* reason, day of the last content (Y-m-d or null), members, activity of the last 30 days and of the 30 before
     */
    public function toFollow(bool $allSpaces = false): array
    {
        $spaces = $this->cached(['community-insights.spaces-to-follow', $this->series->to], fn(): array => $this->readToFollow());

        return $this->listed($spaces, $allSpaces, Series::RANGE_90D);
    }

    /**
     * What a list of spaces shows to who asks.
     *
     * @param array<int, array{id: int, guid: string, row: array}> $spaces
     * @return array{rows: array<int, array>, links: array<int, string>, total: int}
     */
    private function listed(array $spaces, bool $allSpaces, string $range): array
    {
        if (!$allSpaces && !self::managesSpaces()) {
            // After the cache, which is shared by all the users, and before
            // the limit: the list of one user is never shown to another.
            $visible = array_flip(array_map('intval', Space::find()->visible()->select('space.id')->column()));
            $spaces = array_values(array_filter($spaces, static fn(array $one) => isset($visible[$one['id']])));
        }
        $listed = array_slice($spaces, 0, self::MAX_SPACES);

        return [
            'rows' => array_column($listed, 'row'),
            'links' => array_map(static fn(array $one) => Url::to(['/community-insights/space/index', 'cguid' => $one['guid'], 'range' => $range]), $listed),
            'total' => count($spaces),
        ];
    }

    /**
     * True for who has "Manage spaces", and so sees every space in the
     * administration. Space::find()->visible() means to let them through,
     * but asks the permissions of their profile instead of the ones of their
     * groups (HumHub 1.19.5), and hides the private spaces they are not
     * members of. An administrator acting as another user without access to
     * private content is left to visible().
     */
    private static function managesSpaces(): bool
    {
        $user = Yii::$app->user;
        // Its own permission manager: the one of the user component stays the
        // one of the user before when the identity changes within a request.
        if ($user->isGuest || !(new PermissionManager(['subject' => $user->getIdentity()]))->can(ManageSpaces::class)) {
            return false;
        }

        return !$user->canGetProperty('impersonation') || $user->impersonation->canAccessPrivateContent();
    }

    /**
     * Every space of a list, whoever asks: filter it before showing it (see
     * listed()). The lists take several grouped queries over content,
     * comments and likes (whose creation date has no index in HumHub): they
     * are kept for a few minutes, so that opening the tab again costs nothing.
     *
     * @param array<int, string> $key
     * @param callable(): array $read
     */
    private function cached(array $key, callable $read): array
    {
        $seconds = $this->cacheSeconds();
        if ($seconds <= 0) {
            return $read();
        }
        try {
            $cached = Yii::$app->cache->get($key);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (\Throwable $e) {
            Yii::error($e, 'community-insights');
        }
        $spaces = $read();
        try {
            Yii::$app->cache->set($key, $spaces, $seconds);
        } catch (\Throwable $e) {
            Yii::error($e, 'community-insights');
        }

        return $spaces;
    }

    /**
     * Seconds the lists of spaces are kept (Module::$spaceRankingCacheSeconds).
     */
    public function cacheSeconds(): int
    {
        $module = Yii::$app->getModule('community-insights');

        return $module instanceof \humhub\modules\communityInsights\Module ? max(0, $module->spaceRankingCacheSeconds) : 0;
    }

    /**
     * @return array<int, array{id: int, guid: string, activity: int, row: array}>
     */
    private function readActivityBySpace(): array
    {
        $spaces = (new Query())
            ->select(['id', 'guid', 'name'])
            ->from('space')
            ->where(['status' => [Space::STATUS_ENABLED, Space::STATUS_ARCHIVED]])
            ->all();
        $members = $this->members(null, true);
        $newMembers = $this->members(null, false);
        $content = $this->activity('content', null);
        $comments = $this->activity('comment', null);
        $likes = $this->activity('like', null);
        $authors = $this->authors(null);

        $rows = [];
        foreach ($spaces as $space) {
            $id = (int)$space['id'];
            $rows[] = [
                'id' => $id,
                'guid' => (string)$space['guid'],
                'activity' => ($content[$id] ?? 0) + ($comments[$id] ?? 0) + ($likes[$id] ?? 0),
                'row' => [
                    (string)$space['name'],
                    $members[$id] ?? 0,
                    $newMembers[$id] ?? 0,
                    $content[$id] ?? 0,
                    $comments[$id] ?? 0,
                    $likes[$id] ?? 0,
                    $authors[$id] ?? 0,
                ],
            ];
        }
        usort($rows, static fn(array $a, array $b) => [$b['activity'], $b['row'][1], $a['row'][0]] <=> [$a['activity'], $a['row'][1], $b['row'][0]]);

        return $rows;
    }

    /**
     * @return array<int, array{id: int, guid: string, row: array}>
     */
    private function readToFollow(): array
    {
        $today = $this->series->to;
        $recentFrom = date('Y-m-d', strtotime($today . ' -' . self::FOLLOW_DAYS . ' days'));
        $beforeFrom = date('Y-m-d', strtotime($recentFrom . ' -' . self::FOLLOW_DAYS . ' days'));

        $spaces = (new Query())
            ->select(['id', 'guid', 'name'])
            ->from('space')
            ->where(['status' => Space::STATUS_ENABLED])
            ->andWhere(['or', ['created_at' => null], ['<', 'created_at', $recentFrom]])
            ->all();
        // Today included: a space that woke up this morning is not silent.
        $lastContent = array_column((new Query())
            ->select(['space' => 's.id', 'day' => 'DATE(MAX(x.created_at))'])
            ->from(['x' => 'content'])
            ->innerJoin(['s' => 'space'], 's.contentcontainer_id = x.contentcontainer_id')
            ->where(['x.state' => Content::STATE_PUBLISHED])
            ->groupBy('s.id')
            ->all(), 'day', 'space');
        $members = $this->members(null, true);
        // Two windows of 30 days ended: today would make the last one longer.
        $recent = [];
        $before = [];
        foreach (['content', 'comment', 'like'] as $table) {
            $rows = $this->rows($table, null)
                ->select(['space' => 's.id', 'recent' => 'SUM(CASE WHEN x.created_at >= :recentFrom THEN 1 ELSE 0 END)', 'n' => 'COUNT(*)'])
                ->andWhere(['>=', 'x.created_at', $beforeFrom])
                ->andWhere(['<', 'x.created_at', $today])
                ->addParams([':recentFrom' => $recentFrom])
                ->groupBy('s.id')
                ->all();
            foreach ($rows as $row) {
                $id = (int)$row['space'];
                $recent[$id] = ($recent[$id] ?? 0) + (int)$row['recent'];
                $before[$id] = ($before[$id] ?? 0) + (int)$row['n'] - (int)$row['recent'];
            }
        }

        $list = [];
        foreach ($spaces as $space) {
            $id = (int)$space['id'];
            $day = $lastContent[$id] ?? null;
            $now = $recent[$id] ?? 0;
            $then = $before[$id] ?? 0;
            $reason = match (true) {
                $day === null => self::FOLLOW_NEVER,
                $day < $recentFrom => self::FOLLOW_SILENT,
                $then >= self::FOLLOW_MIN_ACTIVITY && $now * 2 <= $then => self::FOLLOW_DECLINING,
                default => null,
            };
            if ($reason !== null) {
                $list[] = [
                    'id' => $id,
                    'guid' => (string)$space['guid'],
                    'row' => [(string)$space['name'], $reason, $day, $members[$id] ?? 0, $now, $then],
                ];
            }
        }
        // What was lost, then the members waiting, then the name.
        usort($list, static fn(array $a, array $b) => [$b['row'][5] - $b['row'][4], $b['row'][3], $a['row'][0]]
            <=> [$a['row'][5] - $a['row'][4], $a['row'][3], $b['row'][0]]);

        return $list;
    }

    /**
     * The tab of one space, in the format of Report::tab().
     */
    public function report(Space $space): array
    {
        $id = (int)$space->id;
        $count = count($this->series->buckets());
        $period = Series::rangeLabels()[$this->series->range];
        $content = $this->perPeriod('content', $id);
        $comments = $this->perPeriod('comment', $id);
        $likes = $this->perPeriod('like', $id);
        $authors = $this->authorsPerPeriod($id);
        $newMembers = $this->membersPerPeriod($id, false);
        $members = $this->membersPerPeriod($id, true);

        $series = static fn(string $key, string $label, array $values, bool $partial = true) => [
            'key' => $key,
            'label' => $label,
            'values' => $values,
            'rebuilt' => array_fill(0, $count, false),
            'partial' => $partial,
        ];
        $chart = function (string $id, string $title, string $type, array $series) use ($count): array {
            $partial = array_filter($series, static fn(array $one) => $one['partial']) !== [];

            return [
                'incomplete' => $partial && $this->series->step !== Series::STEP_DAY ? $count - 1 : -1,
                'note' => null,
                'id' => $id,
                'title' => $title,
                'type' => $type,
                'unit' => Metrics::UNIT_COUNT,
                'stacked' => false,
                'ownAxis' => false,
                'labels' => $this->series->labels(),
                'keys' => $this->series->keys(),
                'series' => $series,
            ];
        };
        $kpi = static fn(string $label, ?int $value, ?string $hint = null) => ['label' => $label, 'value' => $value, 'hint' => $hint, 'unit' => Metrics::UNIT_COUNT];

        $authorsChart = $chart('space-authors', Yii::t('CommunityInsightsModule.base', 'Authors'), 'column', [
            $series('authors', Yii::t('CommunityInsightsModule.base', 'Authors'), $authors),
        ]);
        if ($this->series->step !== Series::STEP_DAY) {
            $authorsChart['note'] = Yii::t('CommunityInsightsModule.base', 'Users who wrote, commented or liked in the period, each counted once.');
        }

        // Rebuilt from the current members by the day they joined: who left
        // is not there, so the line can only grow. Its name says so.
        $membersChart = $chart('space-members', Yii::t('CommunityInsightsModule.base', 'Current members, by the day they joined'), 'line', [
            $series('members', Yii::t('CommunityInsightsModule.base', 'Current members'), $members, false),
        ]);
        $membersChart['note'] = Yii::t('CommunityInsightsModule.base', 'Not the history of the members: the members of today, counted from the day each one joined. Who left is not counted, so the line never goes down; the space may have had more members in the past.');

        return [
            'kpis' => [
                $kpi(Yii::t('CommunityInsightsModule.base', 'Members'), $this->members($id, true)[$id] ?? 0),
                $kpi(Yii::t('CommunityInsightsModule.base', 'New members'), $this->members($id, false)[$id] ?? 0, $period),
                $kpi(Metrics::label(Metrics::CONTENT_NEW), $this->activity('content', $id)[$id] ?? 0, $period),
                $kpi(Metrics::label(Metrics::COMMENTS_NEW), $this->activity('comment', $id)[$id] ?? 0, $period),
                $kpi(Metrics::label(Metrics::LIKES_NEW), $this->activity('like', $id)[$id] ?? 0, $period),
                $kpi(Yii::t('CommunityInsightsModule.base', 'Authors'), $this->authors($id)[$id] ?? 0,
                    Yii::t('CommunityInsightsModule.base', 'Users who wrote, commented or liked in the period')),
            ],
            'charts' => [
                $membersChart,
                $chart('space-new-members', Yii::t('CommunityInsightsModule.base', 'New members'), 'column', [
                    $series('new-members', Yii::t('CommunityInsightsModule.base', 'New members'), $newMembers),
                ]),
                $chart('space-activity', Yii::t('CommunityInsightsModule.base', 'Content, comments and likes'), 'line', [
                    $series('content', Metrics::label(Metrics::CONTENT_NEW), $content),
                    $series('comments', Metrics::label(Metrics::COMMENTS_NEW), $comments),
                    $series('likes', Metrics::label(Metrics::LIKES_NEW), $likes),
                ]),
                $authorsChart,
            ],
            'tables' => [],
        ];
    }

    /**
     * Members (status member) by space: all of them now, or the ones who
     * joined in the period.
     *
     * @return array<int, int> space id => n
     */
    private function members(?int $space, bool $all): array
    {
        $query = (new Query())
            ->select(['space' => 'space_id', 'n' => 'COUNT(*)'])
            ->from('space_membership')
            ->where(['status' => Membership::STATUS_MEMBER])
            ->groupBy('space_id');
        if ($space !== null) {
            $query->andWhere(['space_id' => $space]);
        }
        if (!$all) {
            $this->inPeriod($query, 'created_at');
        }

        return $this->byId($query);
    }

    /**
     * Published content, comments or likes of the period by space.
     *
     * @return array<int, int> space id => n
     */
    private function activity(string $table, ?int $space): array
    {
        $query = $this->base($table, $space)->select(['space' => 's.id', 'n' => 'COUNT(*)'])->groupBy('s.id');

        return $this->byId($query);
    }

    /**
     * Users who wrote, commented or liked in the period, each once.
     *
     * @return array<int, int> space id => n
     */
    private function authors(?int $space): array
    {
        $union = null;
        foreach (['content', 'comment', 'like'] as $table) {
            $one = $this->base($table, $space)->select(['space' => 's.id', 'author' => 'x.created_by']);
            $union = $union === null ? $one : $union->union($one, true);
        }
        $query = (new Query())->select(['space', 'n' => 'COUNT(DISTINCT author)'])->from(['t' => $union])->groupBy('space');

        return $this->byId($query);
    }

    /**
     * @return array<int, int> value per period of the series
     */
    private function perPeriod(string $table, int $space): array
    {
        $rows = $this->base($table, $space)
            ->select(['day' => 'DATE(x.created_at)', 'n' => 'COUNT(*)'])
            ->groupBy('day')
            ->all();

        return $this->toPeriods($rows);
    }

    /**
     * @return array<int, int> distinct authors per period of the series
     */
    private function authorsPerPeriod(int $space): array
    {
        $union = null;
        foreach (['content', 'comment', 'like'] as $table) {
            $one = $this->base($table, $space)->select(['day' => 'DATE(x.created_at)', 'author' => 'x.created_by'])->distinct();
            $union = $union === null ? $one : $union->union($one);
        }
        $sets = array_fill(0, count($this->series->buckets()), []);
        foreach ((new Query())->from(['t' => $union])->all() as $row) {
            $i = $this->bucketOf((string)$row['day']);
            if ($i !== null) {
                $sets[$i][(int)$row['author']] = true;
            }
        }

        return array_map('count', $sets);
    }

    /**
     * Members per period: who joined, or the members at the end of each
     * period (the current members, by the day they joined).
     *
     * @return array<int, int>
     */
    private function membersPerPeriod(int $space, bool $total): array
    {
        $query = (new Query())
            ->select(['day' => 'DATE(created_at)', 'n' => 'COUNT(*)'])
            ->from('space_membership')
            ->where(['space_id' => $space, 'status' => Membership::STATUS_MEMBER])
            ->groupBy('day');
        if (!$total) {
            $this->inPeriod($query, 'created_at');

            return $this->toPeriods($query->all());
        }
        // One pass over the days (in order) and the periods (in order): a
        // running sum, whatever the number of members and periods.
        $values = [];
        $rows = $query->orderBy(['day' => SORT_ASC])->all();
        $i = 0;
        $n = 0;
        $count = count($rows);
        foreach ($this->series->buckets() as $bucket) {
            $end = min($bucket['end'], $this->series->lastComplete);
            // Members without a join date (NULL sorts first) were there from the start.
            while ($i < $count && ($rows[$i]['day'] === null || (string)$rows[$i]['day'] <= $end)) {
                $n += (int)$rows[$i]['n'];
                $i++;
            }
            $values[] = $bucket['start'] > $this->series->lastComplete ? null : $n;
        }

        return $values;
    }

    /**
     * Published content of a space, or the comments or likes on it, created
     * in the period ("x" is the row counted, "s" the space).
     */
    private function base(string $table, ?int $space): Query
    {
        return $this->inPeriod($this->rows($table, $space), 'x.created_at');
    }

    /**
     * The same, whenever created.
     */
    private function rows(string $table, ?int $space): Query
    {
        $query = new Query();
        if ($table === 'content') {
            $query->from(['x' => 'content'])->innerJoin(['s' => 'space'], 's.contentcontainer_id = x.contentcontainer_id')
                ->where(['x.state' => Content::STATE_PUBLISHED]);
        } else {
            $query->from(['x' => $table])->innerJoin(['c' => 'content'], 'c.id = x.content_id')
                ->innerJoin(['s' => 'space'], 's.contentcontainer_id = c.contentcontainer_id')
                ->where(['c.state' => Content::STATE_PUBLISHED]);
        }
        if ($space !== null) {
            $query->andWhere(['s.id' => $space]);
        }

        return $query;
    }

    /**
     * From the first day of the series to the last day ended.
     */
    private function inPeriod(Query $query, string $column): Query
    {
        return $query
            ->andWhere(['>=', $column, $this->series->from])
            ->andWhere(['<', $column, date('Y-m-d', strtotime($this->series->lastComplete . ' +1 day'))]);
    }

    /**
     * @param array<int, array{day: string, n: string|int}> $rows
     * @return array<int, int|null> per period; null for a period not started yet
     */
    private function toPeriods(array $rows): array
    {
        $values = [];
        foreach ($this->series->buckets() as $bucket) {
            $values[] = $bucket['start'] > $this->series->lastComplete ? null : 0;
        }
        foreach ($rows as $row) {
            $i = $this->bucketOf((string)$row['day']);
            if ($i !== null && $values[$i] !== null) {
                $values[$i] += (int)$row['n'];
            }
        }

        return $values;
    }

    private function bucketOf(string $day): ?int
    {
        foreach ($this->series->buckets() as $i => $bucket) {
            if ($day >= $bucket['start'] && $day <= $bucket['end']) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @return array<int, int>
     */
    private function byId(Query $query): array
    {
        $values = [];
        foreach ($query->all() as $row) {
            $values[(int)$row['space']] = (int)$row['n'];
        }

        return $values;
    }
}
