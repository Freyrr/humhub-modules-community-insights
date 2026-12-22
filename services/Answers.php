<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\content\models\Content;
use yii\db\Expression;
use yii\db\Query;

/**
 * How much of the published content gets an answer, and how fast: the first
 * comment, or like on the content itself, of a user who is not its author,
 * within DAYS days.
 *
 * Read from the tables of HumHub and not recorded: an answer comes after the
 * day of the content, and the dates are all there also for the past. Content
 * is counted once its DAYS days have passed, otherwise the most recent would
 * always look ignored.
 */
class Answers
{
    /** Days a content has to get its answer. */
    public const DAYS = 7;

    public const COMMENT = 'comment';
    public const LIKE = 'like';
    public const NONE = 'none';

    public function __construct(private readonly Series $series)
    {
    }

    /**
     * Last day whose content had all its days to be answered.
     */
    public function lastDay(): string
    {
        return min($this->series->to, date('Y-m-d', strtotime($this->series->today . ' -' . (self::DAYS + 1) . ' days')));
    }

    /**
     * @return array{total: int, answered: int, minutes: int|null, periods: array<string, array<int, int|null>>}
     *  content counted, content answered, median minutes to the first answer,
     *  and the content per period with a comment, with likes only, without
     *  answer (null: not all its content can be counted yet)
     */
    public function compute(): array
    {
        $rows = ReadCache::get(['community-insights.answers', $this->series->from, $this->lastDay()], fn(): array => $this->read());

        $last = $this->lastDay();
        $buckets = $this->series->buckets();
        $periods = [];
        foreach ([self::COMMENT, self::LIKE, self::NONE] as $kind) {
            $periods[$kind] = array_map(static fn(array $bucket) => $bucket['end'] <= $last ? 0 : null, $buckets);
        }
        $total = 0;
        $answered = 0;
        $minutes = [];
        $i = 0;
        // Both in order of day.
        foreach ($rows as [$day, $kind, $minute, $n]) {
            while (isset($buckets[$i]) && $buckets[$i]['end'] < $day) {
                $i++;
            }
            if (isset($periods[$kind][$i])) {
                $periods[$kind][$i] += $n;
            }
            $total += $n;
            if ($kind !== self::NONE) {
                $answered += $n;
                $minutes[$minute] = ($minutes[$minute] ?? 0) + $n;
            }
        }

        return ['total' => $total, 'answered' => $answered, 'minutes' => self::median($minutes), 'periods' => $periods];
    }

    /**
     * @return array<int, array{0: string, 1: string, 2: int, 3: int}> day, kind, minutes to the first answer, content; by day
     */
    private function read(): array
    {
        $first = static fn(string $table) => (new Query())
            ->select('MIN(a.created_at)')
            ->from(['a' => $table])
            ->where('a.content_id = c.id AND a.created_at >= c.created_at')
            ->andWhere(new Expression('a.created_at < c.created_at + INTERVAL ' . self::DAYS . ' DAY'))
            // The author does not answer to themself.
            ->andWhere('c.created_by IS NULL OR a.created_by <> c.created_by');
        $content = (new Query())
            ->select([
                'day' => new Expression('DATE(c.created_at)'),
                'created' => 'c.created_at',
                'commented' => $first('comment'),
                // A like on a comment is not an answer to the content.
                'liked' => $first('like')->andWhere(['a.content_addon_record_id' => null]),
            ])
            ->from(['c' => 'content'])
            ->where(['c.state' => Content::STATE_PUBLISHED])
            ->andWhere(['>=', 'c.created_at', $this->series->from])
            ->andWhere(['<', 'c.created_at', date('Y-m-d', strtotime($this->lastDay() . ' +1 day'))]);
        $rows = (new Query())
            ->select([
                'day',
                'kind' => new Expression("CASE WHEN commented IS NOT NULL THEN 'comment' WHEN liked IS NOT NULL THEN 'like' ELSE 'none' END"),
                'minutes' => new Expression('TIMESTAMPDIFF(MINUTE, created, LEAST(COALESCE(commented, liked), COALESCE(liked, commented)))'),
                'n' => new Expression('COUNT(*)'),
            ])
            ->from(['t' => $content])
            ->groupBy(['day', 'kind', 'minutes'])
            ->orderBy(['day' => SORT_ASC])
            ->all();

        return array_map(static fn(array $row) => [(string)$row['day'], (string)$row['kind'], (int)$row['minutes'], (int)$row['n']], $rows);
    }

    /**
     * The median and not the average, which a few late answers would move.
     *
     * @param array<int, int> $counts minutes => how many
     */
    private static function median(array $counts): ?int
    {
        $n = array_sum($counts);
        if ($n === 0) {
            return null;
        }
        ksort($counts);
        $low = null;
        $seen = 0;
        foreach ($counts as $minutes => $count) {
            $seen += $count;
            if ($low === null && $seen * 2 >= $n) {
                $low = $minutes;
            }
            // The middle one, or the average of the two in the middle.
            if ($seen * 2 > $n) {
                return (int)round(($low + $minutes) / 2);
            }
        }

        return $low;
    }
}
