<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\communityInsights\jobs\BackfillJob;
use humhub\modules\communityInsights\models\DailyValue;
use humhub\modules\communityInsights\Module;
use Throwable;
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
 *
 * Rebuilding again gives the same values: a rebuild can be requested any
 * number of times. Only one runs at a time (a lock in the database, valid
 * across servers and queue workers); one requested while another runs is
 * not lost: the running one starts over once at its end and replaces the
 * values it rebuilt, so that data imported in the meantime is included.
 */
class Backfill
{
    private const MUTEX = 'community-insights-backfill';

    /** Settings of the state of the rebuild (unix times, and a flag). */
    public const SETTING_QUEUED = 'backfillQueuedAt';
    public const SETTING_STARTED = 'backfillStartedAt';
    public const SETTING_FAILED = 'backfillFailedAt';
    public const SETTING_AGAIN = 'backfillAgain';

    public const STATE_IDLE = 'idle';
    public const STATE_QUEUED = 'queued';
    public const STATE_RUNNING = 'running';
    public const STATE_FAILED = 'failed';

    /** What queue() did. */
    public const QUEUE_ADDED = 'added';
    public const QUEUE_PENDING = 'pending';
    public const QUEUE_AGAIN = 'again';

    /** A rebuild queued longer ago than this and not done is considered lost (the queue was cleared). */
    public const STALE_SECONDS = 86400;

    /** Times a rebuild starts over for requests that came while it ran. */
    private const MAX_REPEATS = 3;

    private Module $module;

    public function __construct(?Module $module = null)
    {
        $this->module = $module ?? Yii::$app->getModule('community-insights');
    }

    /**
     * The state of the rebuild, for the page: idle, queued (waiting for the
     * queue), running or failed (the last one ended with an error).
     *
     * @return array{state: string, since: int|null}
     */
    public static function state(Module $module, ?int $now = null): array
    {
        $now ??= time();
        $settings = $module->settings;
        $queued = (int)$settings->getUncached(self::SETTING_QUEUED);
        $started = (int)$settings->getUncached(self::SETTING_STARTED);
        if ($queued > 0 && $now - $queued < self::STALE_SECONDS) {
            if ($started === 0 || $started < $queued) {
                return ['state' => self::STATE_QUEUED, 'since' => $queued];
            }
            // Started: still running only if the lock is held (a worker
            // that died releases it with its database connection).
            if (!Yii::$app->mutex->acquire(self::MUTEX)) {
                return ['state' => self::STATE_RUNNING, 'since' => $started];
            }
            Yii::$app->mutex->release(self::MUTEX);
        }
        $failed = (int)$settings->getUncached(self::SETTING_FAILED);
        if ($failed > 0) {
            return ['state' => self::STATE_FAILED, 'since' => $failed];
        }

        return ['state' => self::STATE_IDLE, 'since' => null];
    }

    /**
     * Requests a rebuild. Nothing is queued twice: a rebuild waiting in the
     * queue will read the data as it is when it runs; one running starts
     * over at its end.
     *
     * @param bool $replace delete the values rebuilt before and rebuild them
     * @return string QUEUE_ADDED, QUEUE_PENDING (one was waiting already) or QUEUE_AGAIN (the running one starts over)
     */
    public static function queue(Module $module, bool $replace = true, ?int $now = null): string
    {
        $now ??= time();
        $state = self::state($module, $now)['state'];
        if ($state === self::STATE_QUEUED) {
            return self::QUEUE_PENDING;
        }
        if ($state === self::STATE_RUNNING) {
            $module->settings->set(self::SETTING_AGAIN, 1);

            return self::QUEUE_AGAIN;
        }
        $module->settings->set(self::SETTING_QUEUED, $now);
        Yii::$app->queue->push(new BackfillJob(['replace' => $replace]));

        return self::QUEUE_ADDED;
    }

    /**
     * @param bool $replace delete the values rebuilt before and rebuild them
     * @return array{days: int, values: int, from: string}|null what was written; null when another rebuild is in progress (it starts over at its end)
     */
    public function run(bool $replace = false, ?int $now = null, bool $last = false): ?array
    {
        $settings = $this->module->settings;
        $mutex = Yii::$app->mutex;
        if (!$mutex->acquire(self::MUTEX)) {
            // The running rebuild starts over at its end. It may have checked
            // the flag already and be about to release the lock: try again.
            $settings->set(self::SETTING_AGAIN, 1);
            if (!$mutex->acquire(self::MUTEX)) {
                return null;
            }
        }
        try {
            $settings->set(self::SETTING_STARTED, time());
            $repeats = 0;
            do {
                $settings->delete(self::SETTING_AGAIN);
                // Started over: the values of the first pass must not stay.
                $result = $this->rebuild($replace || $repeats > 0, $now ?? time());
            } while ((int)$settings->getUncached(self::SETTING_AGAIN) === 1 && ++$repeats < self::MAX_REPEATS);
            $settings->delete(self::SETTING_QUEUED);
            $settings->delete(self::SETTING_STARTED);
            $settings->delete(self::SETTING_FAILED);
        } catch (Throwable $e) {
            $settings->set(self::SETTING_FAILED, time());
            $settings->delete(self::SETTING_QUEUED);
            $settings->delete(self::SETTING_STARTED);
            $settings->delete(self::SETTING_AGAIN);
            throw $e;
        } finally {
            $mutex->release(self::MUTEX);
        }
        // A request that came between the last check and the release.
        if (!$last && (int)$settings->getUncached(self::SETTING_AGAIN) === 1) {
            return $this->run(true, $now, true) ?? $result;
        }

        return $result;
    }

    /**
     * @return array{days: int, values: int, from: string}
     */
    private function rebuild(bool $replace, int $now): array
    {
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
    }
}
