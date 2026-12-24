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
        $last = $this->lastDay();
        [$counts, $minutes] = ReadCache::get(['community-insights.answers-by-period', $this->series->range, $this->series->from, $last],
            fn(): array => [$this->perPeriod(), $this->minutes()]);

        $periods = [];
        foreach ([self::COMMENT, self::LIKE, self::NONE] as $kind) {
            $periods[$kind] = array_map(static fn(array $bucket) => $bucket['end'] <= $last ? $counts[$kind][$bucket['start']] ?? 0 : null, $this->series->buckets());
        }
        $sums = array_map('array_sum', $counts);
        $total = array_sum($sums);

        return ['total' => $total, 'answered' => $total - ($sums[self::NONE] ?? 0), 'minutes' => self::median($minutes), 'periods' => $periods];
    }

    /**
     * Grouped by the database per period of the chart: a few rows, however
     * much content there is.
     *
     * @return array<string, array<string, int>> kind => first day of the period => content
     */
    private function perPeriod(): array
    {
        $rows = (new Query())
            ->select([
                'day',
                'kind' => new Expression("CASE WHEN commented IS NOT NULL THEN 'comment' WHEN liked IS NOT NULL THEN 'like' ELSE 'none' END"),
                'n' => new Expression('COUNT(*)'),
            ])
            ->from(['t' => $this->firstAnswers()])
            ->groupBy(['day', 'kind'])
            ->all();
        $counts = [];
        foreach ($rows as $row) {
            $counts[$row['kind']][$this->series->periodStart((string)$row['day'])] = (int)$row['n'];
        }

        return $counts;
    }

    /**
     * For the median of the whole period: at most one row per minute of DAYS
     * days (about 10,000), whatever the period and the content.
     *
     * @return array<int, int> minutes to the first answer => content
     */
    private function minutes(): array
    {
        $rows = (new Query())
            ->select([
                'minutes' => new Expression('TIMESTAMPDIFF(MINUTE, created, LEAST(COALESCE(commented, liked), COALESCE(liked, commented)))'),
                'n' => new Expression('COUNT(*)'),
            ])
            ->from(['t' => $this->firstAnswers()])
            ->where('commented IS NOT NULL OR liked IS NOT NULL')
            ->groupBy(['minutes'])
            ->all();

        return array_map('intval', array_column($rows, 'n', 'minutes'));
    }

    /**
     * Each content with the first day of its period, and its first comment
     * and like of another user.
     */
    private function firstAnswers(): Query
    {
        $first = static fn(string $table) => (new Query())
            ->select('MIN(a.created_at)')
            ->from(['a' => $table])
            ->where('a.content_id = c.id AND a.created_at >= c.created_at')
            ->andWhere(new Expression('a.created_at < c.created_at + INTERVAL ' . self::DAYS . ' DAY'))
            // The author does not answer to themself.
            ->andWhere('c.created_by IS NULL OR a.created_by <> c.created_by');

        return (new Query())
            ->select([
                'day' => $this->series->periodOf('c.created_at'),
                'created' => 'c.created_at',
                'commented' => $first('comment'),
                // A like on a comment is not an answer to the content.
                'liked' => $first('like')->andWhere(['a.content_addon_record_id' => null]),
            ])
            ->from(['c' => 'content'])
            ->where(['c.state' => Content::STATE_PUBLISHED])
            ->andWhere(['>=', 'c.created_at', $this->series->from])
            ->andWhere(['<', 'c.created_at', date('Y-m-d', strtotime($this->lastDay() . ' +1 day'))]);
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
