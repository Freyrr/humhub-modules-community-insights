<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use Yii;

/**
 * Reading of the figures of the last 90 days, as traffic lights:
 *
 * - red: something is wrong now, and asks for an action;
 * - yellow: a trend is getting worse, worth watching before it turns red;
 * - green: something is going well, or suggests what to do more of.
 *
 * Every rule is a simple comparison of figures the module already has:
 * no machine learning, no hidden state. A rule that cannot read its
 * figures says nothing instead of guessing.
 */
class Signals
{
    public const RED = 'red';
    public const YELLOW = 'yellow';
    public const GREEN = 'green';

    /**
     * Authors in the last 30 days below which the share of the top 10 says
     * nothing: with 10 authors or fewer it is 100% by definition.
     */
    public const MIN_AUTHORS_FOR_CONCENTRATION = 30;

    /** Good news of fewer users than this is chance, not a trend. */
    public const MIN_USERS = 3;

    private Series $series;

    public function __construct(?Series $series = null)
    {
        $this->series = $series ?? new Series(Series::RANGE_90D);
    }

    /**
     * @return array<int, array{level: string, text: string}> red first, then yellow, then green
     */
    public function compute(): array
    {
        $signals = [];
        $redKeys = [];
        foreach ($this->reds() as $key => $text) {
            $signals[] = ['level' => self::RED, 'text' => $text];
            $redKeys[] = $key;
        }
        // A trend already told as red is not repeated in yellow.
        foreach ($this->yellows() as $key => $text) {
            if (!in_array($key, $redKeys, true)) {
                $signals[] = ['level' => self::YELLOW, 'text' => $text];
            }
        }
        foreach ($this->greens() as $text) {
            $signals[] = ['level' => self::GREEN, 'text' => $text];
        }

        return $signals;
    }

    /**
     * @return array<string, string> key of the figure => text
     */
    private function reds(): array
    {
        $out = [];

        // Silence: nothing written in a week, in a community that writes.
        $newContent = $this->daily(Metrics::CONTENT_NEW);
        $lastWeek = array_sum(array_slice($newContent, -7));
        // Not when the daily run is late: the last days recorded are not the last 7.
        $recent = $this->series->lastComplete >= date('Y-m-d', strtotime($this->series->yesterday . ' -1 day'));
        if ($recent && $lastWeek === 0 && array_sum($newContent) > 0) {
            $out['content'] = Yii::t('CommunityInsightsModule.base', 'Nothing was published in the last 7 days. A community that does not write loses its readers: consider posting something yourself or asking a member to.');
        }

        // Monthly active users collapsed against their best of the period.
        $mau = $this->daily(Metrics::ACTIVE_MONTH);
        if ($mau !== []) {
            $latest = end($mau);
            $best = max($mau);
            if ($best >= 5 && $latest <= $best / 2) {
                $out['active'] = Yii::t('CommunityInsightsModule.base', 'The monthly active users are half of their best of the period ({count} against {best}). Find out what changed: an event, a technical problem, a conflict.', [
                    'count' => $latest,
                    'best' => $best,
                ]);
            }
        }

        // The community depends on a handful of authors.
        $concentration = $this->series->latest(Metrics::AUTHORS_CONCENTRATION);
        if ($concentration !== null && $concentration >= 70 && $this->enoughAuthors()) {
            $out['concentration'] = Yii::t('CommunityInsightsModule.base', 'The 10 most active authors write {percent}% of the content and comments. If a few of them stop, the community stalls: involve new authors explicitly.', [
                'percent' => $concentration,
            ]);
        }

        return $out;
    }

    /**
     * @return array<string, string> key of the figure => text
     */
    private function yellows(): array
    {
        $out = [];

        // Active users declining over the last month.
        $mau = $this->daily(Metrics::ACTIVE_MONTH);
        if (count($mau) >= 60) {
            $latest = end($mau);
            $keys = array_keys($mau);
            $monthAgo = $mau[$keys[count($keys) - 31]] ?? null;
            if ($monthAgo && $latest < $monthAgo * 0.85) {
                $out['active'] = Yii::t('CommunityInsightsModule.base', 'The monthly active users declined by {percent}% in a month. Not yet a problem, but a trend to understand before it continues.', [
                    'percent' => (int)round((1 - $latest / $monthAgo) * 100),
                ]);
            }
        }

        // Fewer new members than before.
        $newUsers = $this->daily(Metrics::USERS_NEW);
        if (count($newUsers) >= 60) {
            $lastMonth = array_sum(array_slice($newUsers, -30));
            $before = array_sum(array_slice($newUsers, -60, 30));
            if ($before >= 4 && $lastMonth <= $before / 2) {
                $out['registrations'] = Yii::t('CommunityInsightsModule.base', 'New registrations halved against the month before ({count} against {before}). If growth matters, check how members invite others.', [
                    'count' => $lastMonth,
                    'before' => $before,
                ]);
            }
        }

        // Fewer authors writing.
        $authors = $this->daily(Metrics::AUTHORS_MONTH);
        if (count($authors) >= 60) {
            $latest = end($authors);
            $keys = array_keys($authors);
            $monthAgo = $authors[$keys[count($keys) - 31]] ?? null;
            if ($monthAgo && $latest < $monthAgo * 0.8) {
                $out['authors'] = Yii::t('CommunityInsightsModule.base', 'The users who write or react declined by {percent}% in a month ({before} to {count}). Fewer voices today can mean fewer readers tomorrow.', [
                    'percent' => (int)round((1 - $latest / $monthAgo) * 100),
                    'before' => $monthAgo,
                    'count' => $latest,
                ]);
            }
        }

        return $out;
    }

    /**
     * @return string[]
     */
    private function greens(): array
    {
        $out = [];

        // Active users growing.
        $mau = $this->daily(Metrics::ACTIVE_MONTH);
        if (count($mau) >= 60) {
            $latest = end($mau);
            $keys = array_keys($mau);
            $monthAgo = $mau[$keys[count($keys) - 31]] ?? null;
            if ($monthAgo && $latest >= $monthAgo * 1.1 && $latest - $monthAgo >= self::MIN_USERS) {
                $out[] = Yii::t('CommunityInsightsModule.base', 'The monthly active users grew by {percent}% in a month ({before} to {count}).', [
                    'before' => $monthAgo,
                    'count' => $latest,
                    'percent' => (int)round(($latest / $monthAgo - 1) * 100),
                ]);
            }
        }

        // Members coming back.
        $reactivated = array_sum(array_slice($this->daily(Metrics::USERS_REACTIVATED), -30));
        if ($reactivated >= self::MIN_USERS) {
            $out[] = Yii::t('CommunityInsightsModule.base', '{count} members came back after at least a month of absence, in the last 30 days.', [
                'count' => $reactivated,
            ]);
        }

        // The authorship spreads.
        $concentration = $this->daily(Metrics::AUTHORS_CONCENTRATION);
        if (count($concentration) >= 60 && $this->enoughAuthors()) {
            $latest = end($concentration);
            $first = reset($concentration);
            if ($first - $latest >= 10) {
                $out[] = Yii::t('CommunityInsightsModule.base', 'The contributions spread over more authors: the share of the top 10 fell by {percent} points in the period. A community of many voices is a resilient one.', [
                    'percent' => $first - $latest,
                ]);
            }
        }

        return $out;
    }

    private function enoughAuthors(): bool
    {
        return ($this->series->latest(Metrics::AUTHORS_MONTH) ?? 0) >= self::MIN_AUTHORS_FOR_CONCENTRATION;
    }

    /**
     * The daily values of a metric over the period (missing days are left
     * out), keys preserved.
     *
     * @return array<int, int>
     */
    private function daily(string $metric): array
    {
        return array_filter($this->series->sum($metric)['values'], 'is_int');
    }
}
