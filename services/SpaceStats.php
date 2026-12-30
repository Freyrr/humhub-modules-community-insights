<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\admin\permissions\ManageSpaces;
use humhub\modules\content\models\Content;
use humhub\modules\space\models\Membership;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use humhub\modules\user\components\PermissionManager;
use Yii;
use yii\db\Expression;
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

    /** @var array{0: string, 1: string}|null first and last day read instead of the period (see before()) */
    private ?array $window = null;

    public function __construct(private readonly Series $series)
    {
    }

    /**
     * The same figures over as many days just before the period; null when
     * there is no such period, or the space did not exist for all of it.
     */
    private function before(Space $space): ?self
    {
        if ($this->series->range === Series::RANGE_ALL || $this->series->from > $this->series->lastEnded) {
            return null;
        }
        $window = $this->series->daysBefore($this->series->lastEnded);
        if ($space->created_at !== null && substr((string)$space->created_at, 0, 10) > $window[0]) {
            return null;
        }
        $before = clone $this;
        $before->window = $window;

        return $before;
    }

    /**
     * One row per space, the most active first: name, members now, new
     * members, content, comments, likes and authors of the period.
     *
     * Only the spaces the current user can see, as HumHub decides it: a
     * private space is listed for its members and for who may manage
     * spaces. $allSpaces lists every space whoever asks (the console).
     *
     * @return array{rows: array<int, array>, links: array<int, string|null>, total: int}
     */
    public function ranking(bool $allSpaces = false): array
    {
        // Per period and day.
        $spaces = ReadCache::get(['community-insights.space-activity', $this->series->range, $this->series->from, $this->series->lastEnded],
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
     * @return array{rows: array<int, array>, links: array<int, string|null>, total: int} rows: name, FOLLOW_* reason, day of the last content (Y-m-d or null), members, activity of the last 30 days and of the 30 before
     */
    public function toFollow(bool $allSpaces = false): array
    {
        $spaces = ReadCache::get(['community-insights.spaces-to-follow', $this->series->today], fn(): array => $this->readToFollow());

        return $this->listed($spaces, $allSpaces, Series::RANGE_90D);
    }

    /**
     * What a list of spaces shows to who asks.
     *
     * @param array<int, array{id: int, guid: string, row: array}> $spaces
     * @return array{rows: array<int, array>, links: array<int, string|null>, total: int}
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
        // The console has no user and no links.
        $closed = $allSpaces ? [] : array_flip(array_map('intval', self::closed('id')->column()));

        return [
            'rows' => array_column($listed, 'row'),
            'links' => array_map(static fn(array $one) => isset($closed[$one['id']]) ? null
                : Url::to(['/community-insights/space/index', 'cguid' => $one['guid'], 'range' => $range]), $listed),
            'total' => count($spaces),
        ];
    }

    /**
     * The private spaces whose pages HumHub answers with "not found" to the
     * current user: who is not a member, unless a system administrator. Who
     * has "Manage spaces" sees their names, but cannot open them (see
     * humhub\modules\space\behaviors\SpaceController).
     */
    public static function closed(string $column): Query
    {
        $user = Yii::$app->user;
        $query = (new Query())->select($column)->from('space')->where(['visibility' => Space::VISIBILITY_NONE]);
        if ($user->isGuest || ($user->canGetProperty('impersonation') && !$user->impersonation->canAccessPrivateContent())) {
            return $query;
        }

        return $user->isAdmin() ? $query->andWhere('0 = 1')
            : $query->andWhere(['not in', 'id', (new Query())->select('space_id')->from('space_membership')->where(['user_id' => $user->id])]);
    }

    /**
     * True for who has "Manage spaces", and so sees every space in the
     * administration. Space::find()->visible() means to let them through,
     * but asks the permissions of their profile instead of the ones of their
     * groups (HumHub 1.19.5 and 1.19.6), and hides the private spaces they are not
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
     * Seconds the lists of spaces are kept (Module::$spaceRankingCacheSeconds).
     */
    public function cacheSeconds(): int
    {
        return ReadCache::seconds();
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
        $content = $this->activity('content');
        $comments = $this->activity('comment');
        $likes = $this->activity('like');
        $authors = $this->authors();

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
        $today = $this->series->today;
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
        $period = $this->series->label();
        $before = $this->before($space);
        // Per period and day, and with or without the days before.
        $written = ReadCache::get(['community-insights.space', $id, $this->series->range, $this->series->from, $this->series->lastEnded, $before?->window],
            fn(): array => $this->contributions($id, $before?->window[0]));
        $newMembers = $this->membersPerPeriod($id, false);
        $members = $this->membersPerPeriod($id, true);

        $series = static fn(string $key, string $label, array $values, bool $partial = true) => [
            'key' => $key,
            'label' => $label,
            'values' => $values,
            'rebuilt' => array_fill(0, $count, false),
            'partial' => $partial,
        ];
        $chart = function (string $id, string $title, string $type, array $series): array {
            $partial = array_filter($series, static fn(array $one) => $one['partial']) !== [];

            return [
                'incomplete' => $partial ? $this->series->incomplete() : -1,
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
        // A period of today only: not counted yet, and not 0.
        $counted = fn(int $value): ?int => $this->series->from <= $this->series->lastEnded ? $value : null;
        $kpi = static fn(string $label, ?int $value, ?string $hint = null, ?int $previous = null) => [
            'label' => $label, 'value' => $value, 'hint' => $hint, 'unit' => Metrics::UNIT_COUNT, 'previous' => $previous];
        // A figure of the period, with the one of the period before.
        $flow = static function (string $label, int $total, ?int $previous, string $hint) use ($kpi, $counted): array {
            return $kpi($label, $counted($total), $previous === null ? $hint
                : Yii::t('CommunityInsightsModule.base', '{period} ({before} in the previous one)', ['period' => $hint, 'before' => Yii::$app->formatter->asInteger($previous)]), $previous);
        };

        $authorsChart = $chart('space-authors', Yii::t('CommunityInsightsModule.base', 'Participants'), 'column', [
            $series('authors', Yii::t('CommunityInsightsModule.base', 'Participants'), $written['authors']['periods']),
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
            'periodNotes' => $this->series->notes(),
            'noData' => $this->series->from <= $this->series->lastEnded && !$this->series->isStarted() ? null : $this->series->noData(),
            'kpis' => [
                $kpi(Yii::t('CommunityInsightsModule.base', 'Members'), $this->members($id, true)[$id] ?? 0),
                $flow(Yii::t('CommunityInsightsModule.base', 'New members'), $this->members($id, false)[$id] ?? 0, $before === null ? null : $before->members($id, false)[$id] ?? 0, $period),
                $flow(Metrics::label(Metrics::CONTENT_NEW), $written['content']['total'], $written['content']['before'], $period),
                $flow(Metrics::label(Metrics::COMMENTS_NEW), $written['comment']['total'], $written['comment']['before'], $period),
                $flow(Metrics::label(Metrics::LIKES_NEW), $written['like']['total'], $written['like']['before'], $period),
                $flow(Yii::t('CommunityInsightsModule.base', 'Participants'), $written['authors']['total'], $written['authors']['before'],
                    Yii::t('CommunityInsightsModule.base', 'Users who wrote, commented or liked in the period')),
            ],
            'charts' => [
                $membersChart,
                $chart('space-new-members', Yii::t('CommunityInsightsModule.base', 'New members'), 'column', [
                    $series('new-members', Yii::t('CommunityInsightsModule.base', 'New members'), $newMembers),
                ]),
                $chart('space-activity', Yii::t('CommunityInsightsModule.base', 'Content, comments and likes'), 'line', [
                    $series('content', Metrics::label(Metrics::CONTENT_NEW), $written['content']['periods']),
                    $series('comments', Metrics::label(Metrics::COMMENTS_NEW), $written['comment']['periods']),
                    $series('likes', Metrics::label(Metrics::LIKES_NEW), $written['like']['periods']),
                ]),
                $authorsChart,
            ],
            'tables' => [],
        ];
    }

    /**
     * The members HumHub shows and counts in a space: not the disabled
     * accounts nor the ones still to be approved.
     */
    private static function enabledUsers(): Query
    {
        return (new Query())->select('id')->from('user')->where(['status' => User::STATUS_ENABLED]);
    }

    /**
     * Members (status member, enabled account) by space: all of them now, or the ones who
     * joined in the period.
     *
     * @return array<int, int> space id => n
     */
    private function members(?int $space, bool $all): array
    {
        $query = (new Query())
            ->select(['space' => 'space_id', 'n' => 'COUNT(*)'])
            ->from('space_membership')
            ->where(['status' => Membership::STATUS_MEMBER, 'user_id' => self::enabledUsers()])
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
    private function activity(string $table): array
    {
        $query = $this->base($table)->select(['space' => 's.id', 'n' => 'COUNT(*)'])->groupBy('s.id');

        return $this->byId($query);
    }

    /**
     * Users who wrote, commented or liked in the period, each once.
     *
     * @return array<int, int> space id => n
     */
    private function authors(): array
    {
        $union = null;
        foreach (['content', 'comment', 'like'] as $table) {
            $one = $this->base($table)->select(['space' => 's.id', 'author' => 'x.created_by']);
            $union = $union === null ? $one : $union->union($one, true);
        }
        $query = (new Query())->select(['space', 'n' => 'COUNT(DISTINCT author)'])->from(['t' => $union])->groupBy('space');

        return $this->byId($query);
    }

    /**
     * What was written in a space per period of the series, in all and in
     * the days before it: content, comments, likes, and who did it (each
     * user once). One query per table, for all of them: the comments and the
     * likes have no index on their date, and each query reads all the ones
     * of the space.
     *
     * @param string|null $before first day of the days before the period; null without them
     * @return array<string, array{periods: array<int, int|null>, total: int, before: int|null}> by table, and "authors"
     */
    private function contributions(int $space, ?string $before): array
    {
        $index = array_flip($this->series->keys());
        $empty = ['periods' => $this->toPeriods([]), 'total' => 0, 'before' => $before === null ? null : 0];
        $figures = [];
        $who = $whoTotal = $whoBefore = [];
        foreach (['content', 'comment', 'like'] as $table) {
            $figures[$table] = $empty;
            $rows = $this->rows($table, $space)
                ->select([
                    'period' => new Expression('CASE WHEN x.created_at < :start THEN NULL ELSE ' . $this->series->periodOf('x.created_at')->expression . ' END', [':start' => $this->series->from]),
                    'author' => 'x.created_by',
                    'n' => 'COUNT(*)',
                ])
                ->andWhere(['>=', 'x.created_at', $before ?? $this->series->from])
                ->andWhere(['<', 'x.created_at', date('Y-m-d', strtotime($this->series->lastEnded . ' +1 day'))])
                ->groupBy(['period', 'author']);
            foreach ($rows->each(2000) as $row) {
                $n = (int)$row['n'];
                $author = $row['author'] === null ? null : (int)$row['author'];
                if ($row['period'] === null) {
                    $figures[$table]['before'] += $n;
                    if ($author !== null) {
                        $whoBefore[$author] = true;
                    }
                    continue;
                }
                $figures[$table]['total'] += $n;
                $i = $index[$this->series->periodStart((string)$row['period'])] ?? null;
                if ($i !== null) {
                    $figures[$table]['periods'][$i] += $n;
                }
                if ($author !== null) {
                    $whoTotal[$author] = true;
                    if ($i !== null) {
                        $who[$i][$author] = true;
                    }
                }
            }
        }
        $figures['authors'] = ['total' => count($whoTotal), 'before' => $before === null ? null : count($whoBefore)] + $empty;
        foreach ($who as $i => $authors) {
            $figures['authors']['periods'][$i] = count($authors);
        }

        return $figures;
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
            ->where(['space_id' => $space, 'status' => Membership::STATUS_MEMBER, 'user_id' => self::enabledUsers()])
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
            $end = min($bucket['end'], $this->series->lastEnded);
            // Members without a join date (NULL sorts first) were there from the start.
            while ($i < $count && ($rows[$i]['day'] === null || (string)$rows[$i]['day'] <= $end)) {
                $n += (int)$rows[$i]['n'];
                $i++;
            }
            $values[] = $bucket['start'] > $this->series->lastEnded ? null : $n;
        }

        return $values;
    }

    /**
     * Published content of the spaces, or the comments or likes on it, created
     * in the period ("x" is the row counted, "s" the space).
     */
    private function base(string $table): Query
    {
        return $this->inPeriod($this->rows($table, null), 'x.created_at');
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
     * From the first day of the series to the last day ended, or the days
     * before it.
     */
    private function inPeriod(Query $query, string $column): Query
    {
        [$from, $to] = $this->window ?? [$this->series->from, $this->series->lastEnded];

        return $query
            ->andWhere(['>=', $column, $from])
            ->andWhere(['<', $column, date('Y-m-d', strtotime($to . ' +1 day'))]);
    }

    /**
     * @param array<int, array{day: string, n: string|int}> $rows
     * @return array<int, int|null> per period; null for a period not started yet
     */
    private function toPeriods(array $rows): array
    {
        $values = [];
        foreach ($this->series->buckets() as $bucket) {
            $values[] = $bucket['start'] > $this->series->lastEnded ? null : 0;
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
