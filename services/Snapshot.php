<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\communityInsights\models\ActiveDay;
use humhub\modules\communityInsights\models\DailyValue;
use humhub\modules\communityInsights\models\Sample;
use humhub\modules\communityInsights\Module;
use Yii;
use yii\db\Query;

/**
 * The daily run: records the totals of the day, completes the days that
 * ended since the last run (what was created, the active users, the users
 * online) and deletes the samples and the active users no longer needed.
 */
class Snapshot
{
    private const MUTEX = 'community-insights-snapshot';

    /**
     * Share of the samples expected in a day (at the interval set now)
     * below which the day is incomplete: a peak or an average of a few
     * samples would look measured and say little.
     */
    private const MIN_SAMPLE_SHARE = 0.25;

    private Module $module;

    public function __construct(?Module $module = null)
    {
        $this->module = $module ?? Yii::$app->getModule('community-insights');
    }

    /**
     * @return array<string, int|string>|null what was done; null when another run is in progress
     */
    public function run(?int $now = null): ?array
    {
        if (!Yii::$app->mutex->acquire(self::MUTEX)) {
            return null;
        }
        try {
            return $this->doRun($now ?? time());
        } finally {
            Yii::$app->mutex->release(self::MUTEX);
        }
    }

    /**
     * @return array<string, int|string>
     */
    private function doRun(int $now): array
    {
        $started = microtime(true);
        $today = date('Y-m-d', $now);
        $collector = new Collector();
        $this->module->startRecording();

        DailyStore::putTotals($today, $collector->totals());

        // Days ended since the last run, at most $catchUpDays back and not
        // before the module was installed (older days are rebuilt).
        $yesterday = date('Y-m-d', strtotime($today . ' -1 day'));
        $lastCompleted = (string)$this->module->settings->getUncached('lastCompletedDay');
        $from = max(
            $this->module->getFirstDay(),
            date('Y-m-d', strtotime($today . ' -' . $this->module->catchUpDays . ' days')),
            $lastCompleted === '' ? '' : date('Y-m-d', strtotime($lastCompleted . ' +1 day')),
        );
        $completed = 0;
        if ($from <= $yesterday) {
            $flows = $collector->flows($from, $yesterday);
            $engagement = new Engagement();
            $who = $engagement->compute($from, $yesterday);
            $devices = new Devices($this->module);
            for ($day = $from; $day <= $yesterday; $day = date('Y-m-d', strtotime($day . ' +1 day'))) {
                // What was created is counted from what still exists. Right
                // after the day it is a measure; days the run missed are
                // counted later, without what was deleted in the meantime:
                // rebuilt values, like the history before the installation.
                // The engagement of who writes follows the same rule, being
                // read from the same tables.
                $source = $day === $yesterday ? DailyValue::SOURCE_MEASURED : DailyValue::SOURCE_REBUILT;
                DailyStore::put($day, $flows[$day] ?? [], $source);
                DailyStore::put($day, $who[$day] ?? [], $source);
                $activity = $this->activity($day, $now);
                DailyStore::put($day, $activity);
                // Reactivations and cohorts read the active days, recorded
                // by the same cron runs as the samples: a day the cron jobs
                // missed for long has them sparse, and a count of it would
                // be wrong instead of missing. Same rule as the active users.
                if ($activity !== []) {
                    DailyStore::put($day, $this->measuredOnly($day, $engagement));
                }
                // Devices: only the days with rows (recording switched on).
                // An error here is logged and leaves the other figures alone.
                try {
                    DailyStore::put($day, $devices->daily($day));
                } catch (\Throwable $e) {
                    Yii::error($e, 'community-insights');
                }
                $completed++;
            }
            $this->module->settings->set('lastCompletedDay', $yesterday);
        }

        $purged = $this->purge($now);
        $this->module->settings->set('lastSnapshotAt', $now);

        return [
            'day' => $today,
            'completedDays' => $completed,
            'samplesDeleted' => $purged['samples'],
            'activeDaysDeleted' => $purged['activeDays'],
            'deviceDaysDeleted' => $purged['deviceDays'],
            'seconds' => (int)round(microtime(true) - $started),
        ];
    }

    /**
     * Active users and users online of a day that has ended, from the
     * samples and the active days recorded on that day. Left out when the
     * cron jobs ran for less than a quarter of the day (no samples, or too
     * few): 0, or a peak of a few samples, would be wrong. The
     * weekly and monthly active users are also left out when part of their
     * days has already been deleted (a run missed for weeks).
     *
     * @return array<string, array<string, int>>
     */
    private function activity(string $day, int $now): array
    {
        $online = (new Query())
            ->select([
                'samples' => 'COUNT(*)',
                'max_users' => 'MAX(users)',
                'avg_users' => 'AVG(users)',
                'max_active' => 'MAX(active_users)',
                'max_guests' => 'MAX(guests)',
            ])
            ->from(Sample::tableName())
            ->where(['>=', 'sampled_at', $day . ' 00:00:00'])
            ->andWhere(['<', 'sampled_at', date('Y-m-d', strtotime($day . ' +1 day')) . ' 00:00:00'])
            ->one();
        $expected = 1440 / $this->module->getSampleInterval();
        if ((int)($online['samples'] ?? 0) < max(1, (int)floor($expected * self::MIN_SAMPLE_SHARE))) {
            return [];
        }
        $values = [
            Metrics::ONLINE_MAX => ['' => (int)$online['max_users']],
            Metrics::ONLINE_AVG => ['' => (int)round((float)$online['avg_users'])],
            Metrics::ONLINE_ACTIVE_MAX => ['' => (int)$online['max_active']],
            Metrics::ONLINE_GUESTS_MAX => ['' => (int)$online['max_guests']],
        ];

        $kept = $this->activeDaysKeptFrom($now);
        foreach ([Metrics::ACTIVE_DAY => 1, Metrics::ACTIVE_WEEK => 7, Metrics::ACTIVE_MONTH => 30] as $metric => $days) {
            $first = date('Y-m-d', strtotime($day . ' -' . ($days - 1) . ' days'));
            if ($first < $kept) {
                continue;
            }
            $values[$metric][''] = (int)(new Query())
                ->from(ActiveDay::tableName())
                ->where(['between', 'day', $first, $day])
                ->count('DISTINCT user_id');
        }

        return $values;
    }

    /**
     * The figures of a day that read the active days, measured only: they
     * cannot be rebuilt, the active days of a day missed for long are
     * already deleted.
     *
     * @return array<string, array<string, int>>
     */
    private function measuredOnly(string $day, Engagement $engagement): array
    {
        $values = [Metrics::USERS_REACTIVATED => ['' => $engagement->reactivations($day)]];
        foreach ($engagement->cohorts($day) as $cohort => $row) {
            $values[Metrics::COHORT_SIZE][$cohort] = $row['size'];
            $values[Metrics::COHORT_ACTIVE][$cohort] = $row['active'];
        }

        return $values;
    }

    /**
     * The first day whose active users are still kept.
     */
    private function activeDaysKeptFrom(int $now): string
    {
        return date('Y-m-d', $now - $this->module->activeDayRetentionDays * 86400);
    }

    /**
     * @return array{samples: int, activeDays: int, deviceDays: int}
     */
    private function purge(int $now): array
    {
        $samplesBefore = date('Y-m-d H:i:s', $now - $this->module->getSampleRetentionDays() * 86400);
        $activeBefore = $this->activeDaysKeptFrom($now);

        $deviceDays = 0;
        try {
            $devices = new Devices($this->module);
            // Before the rows go: the first day stays known.
            $devices->since();
            $deviceDays = $devices->purge($now);
        } catch (\Throwable $e) {
            Yii::error($e, 'community-insights');
        }

        return [
            'samples' => Sample::deleteAll(['<', 'sampled_at', $samplesBefore]),
            'activeDays' => ActiveDay::deleteAll(['<', 'day', $activeBefore]),
            'deviceDays' => $deviceDays,
        ];
    }

    /**
     * True when no value is stored yet: the history has not been rebuilt
     * and no daily run took place.
     */
    public static function isEmpty(): bool
    {
        return !DailyValue::find()->exists();
    }
}
