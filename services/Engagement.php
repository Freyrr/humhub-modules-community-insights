<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\communityInsights\models\ActiveDay;
use humhub\modules\content\models\Content;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use yii\db\Query;

/**
 * The engagement figures: who writes, not only who reads.
 *
 * Authors, spaces alive and concentration are read from the tables of
 * HumHub (content, comments, likes), which keep what was created: they are
 * exact, like the flows, and like the flows they miss what was deleted in
 * the meantime when they are counted for a day already passed. They are
 * measured for yesterday and rebuilt for older days, and the history
 * rebuild can compute them for the days before the installation.
 *
 * Reactivations and the cohorts read the active days instead, which are
 * kept for a few weeks only: they are measured at the daily run and
 * cannot be rebuilt.
 *
 * Windows of 7 and 30 days are computed in PHP from the pairs (day, who):
 * one grouped query, however long the period.
 */
class Engagement
{
    /**
     * The figures of every day from $from to $to (Y-m-d, both included):
     * authors per day, week and month, spaces alive in the 30 days up to
     * the day, the share of the top 10 authors. Every day of the period has
     * the counts (zero included: a zero is a fact, not a missing value);
     * only the concentration is left out when nothing was written, being
     * undefined without content.
     *
     * @return array<string, array<string, array<string, int>>> day => metric => dimension => value
     */
    public function compute(string $from, string $to): array
    {
        if ($from > $to) {
            return [];
        }
        // Pairs (day, author) and (day, space) with anything created, from
        // 30 days before the start (the windows of the first days reach back).
        $since = date('Y-m-d', strtotime($from . ' -30 days'));
        $authorPairs = $this->pairs(['content', 'comment', 'like'], $since, $to);
        $spacePairs = $this->spacePairs($since, $to);

        $days = [];
        for ($day = $from; $day <= $to; $day = date('Y-m-d', strtotime($day . ' +1 day'))) {
            $days[$day] = [];
        }

        $this->authors($days, $authorPairs);
        $this->spacesAlive($days, $spacePairs);
        $this->concentration($days, $authorPairs);

        return $days;
    }

    /**
     * Distinct authors per day (who created content, a comment or a like),
     * and per window of 7 and 30 days up to the day.
     *
     * @param array<string, array> $days
     * @param array<string, array<string, array<string, int>>> $pairs day => author => ['n' => int]
     */
    private function authors(array &$days, array $pairs): void
    {
        // Zeros are written too: the average of authors.day is made over
        // the days that have a value, and a window of silence must fall to
        // zero instead of keeping the value before it (carry-forward).
        foreach ($pairs as $day => $authors) {
            if (isset($days[$day])) {
                $days[$day][Metrics::AUTHORS_DAY][''] = count($authors);
            }
        }
        foreach (array_keys($days) as $day) {
            $days[$day][Metrics::AUTHORS_DAY][''] = $days[$day][Metrics::AUTHORS_DAY][''] ?? 0;
        }
        foreach ([Metrics::AUTHORS_WEEK => 7, Metrics::AUTHORS_MONTH => 30] as $metric => $width) {
            foreach ($this->windowCounts(array_keys($days), $pairs, $width) as $day => $count) {
                $days[$day][$metric][''] = $count;
            }
        }
    }

    /**
     * Spaces with published content in the 30 days up to the day.
     *
     * @param array<string, array> $days
     * @param array<string, array<string, int>> $pairs day => space_id => n
     */
    private function spacesAlive(array &$days, array $pairs): void
    {
        // Zero is a fact (no space alive), not a missing value: it is written.
        foreach ($this->windowCounts(array_keys($days), $pairs, 30) as $day => $count) {
            $days[$day][Metrics::SPACES_ACTIVE][''] = $count;
        }
    }

    /**
     * Share of the content and comments of the last 30 days written by the
     * 10 authors who wrote most, in percent. High: the community depends
     * on a few.
     *
     * @param array<string, array> $days
     * @param array<string, array<string, array<string, int>>> $pairs day => author => ['n' => int]
     */
    private function concentration(array &$days, array $pairs): void
    {
        foreach (array_keys($days) as $day) {
            $totals = [];
            $totalsC = [];
            for ($d = 0; $d < 30; $d++) {
                $back = date('Y-m-d', strtotime($day . ' -' . $d . ' days'));
                foreach ($pairs[$back] ?? [] as $author => $row) {
                    // Likes are not authorship of the conversation: content and comments only.
                    $totals[$author] = ($totals[$author] ?? 0) + ($row['posts'] ?? 0) + ($row['comments'] ?? 0);
                    $totalsC[$author] = ($totalsC[$author] ?? 0) + ($row['posts'] ?? 0);
                }
            }
            $sum = array_sum($totals);
            if ($sum > 0) {
                arsort($totals);
                $top = array_sum(array_slice($totals, 0, 10, true));
                $days[$day][Metrics::AUTHORS_CONCENTRATION][''] = (int)round($top / $sum * 100);
            }
            // The same on the content alone, without the comments: the
            // concentration of who writes, against who discusses.
            $sumC = array_sum($totalsC);
            if ($sumC > 0) {
                arsort($totalsC);
                $topC = array_sum(array_slice($totalsC, 0, 10, true));
                $days[$day][Metrics::AUTHORS_CONCENTRATION_CONTENT][''] = (int)round($topC / $sumC * 100);
            }
        }
    }

    /**
     * Distinct keys per window of $width days up to each day, sliding over
     * the pairs (day => key => count-ish).
     *
     * @param string[] $days
     * @param array<string, array<string, mixed>> $pairs
     * @return array<string, int> day => distinct keys in the window
     */
    private function windowCounts(array $days, array $pairs, int $width): array
    {
        $result = [];
        foreach ($days as $day) {
            // The window ends at the day: each key is counted once. Only the
            // set of the current day is kept: the rebuild passes a year of
            // days at a time, and the memory must not grow with them.
            $inWindow = [];
            for ($d = 0; $d < $width; $d++) {
                $back = date('Y-m-d', strtotime($day . ' -' . $d . ' days'));
                foreach ($pairs[$back] ?? [] as $key => $unused) {
                    $inWindow[$key] = true;
                }
            }
            $result[$day] = count($inWindow);
        }

        return $result;
    }

    /**
     * Pairs (day, user) with something created, per table, merged: author
     * => ['n' => rows, 'posts' => rows of content and comment].
     *
     * @param string[] $tables
     * @return array<string, array<string, array{n: int, posts: int}>> day => user_id => counts
     */
    private function pairs(array $tables, string $since, string $to): array
    {
        $pairs = [];
        foreach ($tables as $table) {
            $query = (new Query())
                ->select(['day' => 'DATE(created_at)', 'created_by', 'n' => 'COUNT(*)'])
                ->from($table)
                ->where(['>=', 'created_at', $since])
                ->andWhere(['<', 'created_at', date('Y-m-d', strtotime($to . ' +1 day'))])
                ->andWhere(['IS NOT', 'created_by', null])
                ->groupBy(['day', 'created_by']);
            if ($table === 'content') {
                // Only published content makes an author, like the flows:
                // drafts, scheduled and deleted content are left out.
                $query->andWhere(['state' => Content::STATE_PUBLISHED]);
            }
            foreach ($query->each(2000) as $row) {
                $day = (string)$row['day'];
                $author = (string)$row['created_by'];
                $pairs[$day][$author]['n'] = ($pairs[$day][$author]['n'] ?? 0) + (int)$row['n'];
                foreach (['content' => 'posts', 'comment' => 'comments'] as $t => $key) {
                    if ($table === $t) {
                        $pairs[$day][$author][$key] = ($pairs[$day][$author][$key] ?? 0) + (int)$row['n'];
                    } else {
                        $pairs[$day][$author][$key] = $pairs[$day][$author][$key] ?? 0;
                    }
                }
                if ($table === 'like') {
                    $pairs[$day][$author]['posts'] = $pairs[$day][$author]['posts'] ?? 0;
                    $pairs[$day][$author]['comments'] = $pairs[$day][$author]['comments'] ?? 0;
                }
            }
        }

        return $pairs;
    }

    /**
     * Pairs (day, space) with published content (posts in profiles do not
     * belong to a space).
     *
     * @return array<string, array<string, int>> day => space_id => n
     */
    private function spacePairs(string $since, string $to): array
    {
        $rows = (new Query())
            ->select(['day' => 'DATE(c.created_at)', 'space' => 'cc.pk', 'n' => 'COUNT(*)'])
            ->from(['c' => 'content'])
            ->innerJoin(['cc' => 'contentcontainer'], 'c.contentcontainer_id = cc.id')
            ->where(['cc.class' => Space::class])
            ->andWhere(['c.state' => Content::STATE_PUBLISHED])
            ->andWhere(['>=', 'c.created_at', $since])
            ->andWhere(['<', 'c.created_at', date('Y-m-d', strtotime($to . ' +1 day'))])
            ->groupBy(['day', 'space'])
            ->each(2000);
        $pairs = [];
        foreach ($rows as $row) {
            $pairs[(string)$row['day']][(string)$row['space']] = (int)$row['n'];
        }

        return $pairs;
    }

    /**
     * Users active on the day after a silence of at least 30 days (they
     * have an active day before the silence: a brand new user is not a
     * reactivation). Read from the active days, so only measured at the
     * daily run; a return after a silence longer than the retention of the
     * active days cannot be told from a first activity and is missed.
     */
    public function reactivations(string $day): int
    {
        $rows = (new Query())
            ->select(['user_id', 'prev' => '(SELECT MAX(x.day) FROM ' . ActiveDay::tableName() . ' x WHERE x.user_id = a.user_id AND x.day < :day)'])
            ->from(['a' => ActiveDay::tableName()])
            ->where(['a.day' => $day])
            ->addParams([':day' => $day])
            ->all();
        $silence = date('Y-m-d', strtotime($day . ' -30 days'));
        $count = 0;
        foreach ($rows as $row) {
            if ($row['prev'] !== null && $row['prev'] <= $silence) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * The cohorts (users by month of registration): size of each and share
     * active in the 30 days up to the day, in percent. Read from the
     * active days: measured at the daily run only.
     *
     * @return array<string, array{size: int, active: int}> cohort (YYYY-MM) => values
     */
    public function cohorts(string $day): array
    {
        $sizes = (new Query())
            ->select(['cohort' => "DATE_FORMAT(created_at, '%Y-%m')", 'n' => 'COUNT(*)'])
            ->from('user')
            ->where(['!=', 'status', User::STATUS_SOFT_DELETED])
            ->andWhere(['IS NOT', 'created_at', null])
            ->groupBy(['cohort'])
            ->all();
        $first = date('Y-m-d', strtotime($day . ' -29 days'));
        $active = (new Query())
            ->select(['cohort' => "DATE_FORMAT(u.created_at, '%Y-%m')", 'n' => 'COUNT(DISTINCT a.user_id)'])
            ->from(['a' => ActiveDay::tableName()])
            ->innerJoin(['u' => 'user'], 'a.user_id = u.id')
            ->where(['between', 'a.day', $first, $day])
            // The same users as in the sizes: who was deleted in the meantime is in neither.
            ->andWhere(['!=', 'u.status', User::STATUS_SOFT_DELETED])
            ->groupBy(['cohort'])
            ->all();
        $byActive = array_column($active, 'n', 'cohort');

        $result = [];
        foreach ($sizes as $row) {
            $cohort = (string)$row['cohort'];
            $size = (int)$row['n'];
            if ($size > 0) {
                $result[$cohort] = [
                    'size' => $size,
                    'active' => (int)round((int)($byActive[$cohort] ?? 0) / $size * 100),
                ];
            }
        }

        return $result;
    }

    /**
     * Content created per weekday and hour, over the days given: when the
     * community writes, against when it is online.
     *
     * @return array{rows: array<int, array<int, int>>, max: int, total: int}
     */
    public function publishingHeatmap(int $days): array
    {
        $rows = (new Query())
            ->select([
                'd' => 'WEEKDAY(created_at)',
                'h' => 'HOUR(created_at)',
                'n' => 'COUNT(*)',
            ])
            ->from('content')
            ->where(['state' => Content::STATE_PUBLISHED])
            ->andWhere(['>=', 'created_at', date('Y-m-d', strtotime('-' . $days . ' days'))])
            ->groupBy(['d', 'h'])
            ->all();
        $total = array_sum(array_column($rows, 'n'));
        // Nothing created at an hour is a zero, not a missing value.
        $grid = array_fill(0, 7, array_fill(0, 24, 0));
        $max = 0;
        foreach ($rows as $row) {
            $value = (int)$row['n'];
            $grid[(int)$row['d']][(int)$row['h']] = $value;
            $max = max($max, $value);
        }

        return ['rows' => $grid, 'max' => $max, 'total' => $total];
    }
}
