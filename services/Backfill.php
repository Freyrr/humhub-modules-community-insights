<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\communityInsights\models\DailyValue;
use humhub\modules\communityInsights\Module;
use Yii;

/**
 * Rebuilds the history from the creation dates kept by HumHub, so that the
 * charts go back to the start of the platform from the first day.
 *
 * - What was created on each day, up to yesterday.
 * - The totals of each day, as the running sum of what was created. They
 *   are written only on the days they change: the charts carry a total
 *   forward to the next day with a value.
 *
 * Values already in the table are never replaced: days measured by the
 * module keep their values, and only the days before the installation (and
 * days the daily run missed) get rebuilt ones. What was deleted in the
 * meantime is missing: rebuilt values can be lower than they were, and are
 * marked as rebuilt (DailyValue::SOURCE_REBUILT). Status, visibility, active
 * users and users online cannot be rebuilt.
 */
class Backfill
{
    private const MUTEX = 'community-insights-backfill';

    private Module $module;

    public function __construct(?Module $module = null)
    {
        $this->module = $module ?? Yii::$app->getModule('community-insights');
    }

    /**
     * @param bool $replace delete the values rebuilt before and rebuild them
     * @return array{days: int, values: int, from: string}|null what was written; null when another rebuild is in progress
     */
    public function run(bool $replace = false, ?int $now = null): ?array
    {
        if (!Yii::$app->mutex->acquire(self::MUTEX)) {
            return null;
        }
        try {
            $now ??= time();
            $collector = new Collector();
            $yesterday = date('Y-m-d', strtotime(date('Y-m-d', $now) . ' -1 day'));
            $first = $collector->firstDay();
            $result = ['days' => 0, 'values' => 0, 'from' => ''];

            if ($replace) {
                // Rebuilt values outside the days rebuilt below.
                DailyValue::deleteAll(['and', ['source' => DailyValue::SOURCE_REBUILT],
                    ['or', ['>', 'day', $yesterday], $first === null ? '1=1' : ['<', 'day', $first]]]);
            }
            // A year at a time, each in its own transaction: the memory used
            // and the size of a transaction do not grow with the age of the
            // platform, and the charts never show a year whose old rebuilt
            // values are deleted and the new ones not written yet.
            $running = [];
            $totals = Metrics::rebuiltTotals();
            for ($from = $first; $from !== null && $from <= $yesterday; $from = $next) {
                $next = date('Y-m-d', strtotime($from . ' +1 year'));
                $to = min($yesterday, date('Y-m-d', strtotime($next . ' -1 day')));
                $days = [];
                // The first year also takes anything older than $first
                // (firstDay() reads the oldest rows by id).
                foreach ($collector->flows($from === $first ? null : $from, $to) as $day => $metrics) {
                    $days[$day] = $metrics;
                    foreach ($totals as $total => $flow) {
                        foreach ($metrics[$flow] ?? [] as $dimension => $value) {
                            $running[$total][$dimension] = ($running[$total][$dimension] ?? 0) + $value;
                            $days[$day][$total][$dimension] = $running[$total][$dimension];
                        }
                    }
                    foreach ($days[$day] as $dimensions) {
                        $result['values'] += count($dimensions);
                    }
                }
                // Who writes is read from the same permanent tables and can
                // be rebuilt just as well (the 30-day windows reach back
                // before the first day of the year, as they should).
                $engagementFrom = $from === $first && $days !== [] ? min($from, (string)min(array_keys($days))) : $from;
                foreach ((new Engagement())->compute($engagementFrom, $to) as $day => $metrics) {
                    foreach ($metrics as $metric => $dimensions) {
                        foreach ($dimensions as $dimension => $value) {
                            $days[$day][$metric][$dimension] = $value;
                        }
                    }
                }
                $transaction = Yii::$app->db->beginTransaction();
                try {
                    if ($replace) {
                        DailyValue::deleteAll(['and', ['source' => DailyValue::SOURCE_REBUILT],
                            $from === $first ? ['<=', 'day', $to] : ['between', 'day', $from, $to]]);
                    }
                    DailyStore::addMissing($days);
                    $transaction->commit();
                } catch (\Throwable $e) {
                    $transaction->rollBack();
                    throw $e;
                }
                $result['days'] += count($days);
                if ($result['from'] === '' && $days !== []) {
                    $result['from'] = (string)array_key_first($days);
                }
            }
            $this->module->settings->set('backfillAt', $now);

            return $result;
        } finally {
            Yii::$app->mutex->release(self::MUTEX);
        }
    }
}
