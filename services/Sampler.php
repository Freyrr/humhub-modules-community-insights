<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\communityInsights\models\ActiveDay;
use humhub\modules\communityInsights\models\Sample;
use humhub\modules\communityInsights\Module;
use Yii;
use yii\db\Query;

/**
 * Samples of the sessions of HumHub.
 *
 * HumHub keeps its sessions in the table user_http_session and, at every
 * request, sets their "expire" column to the time of the request plus the
 * session timeout (User::$authTimeout, 1400 seconds by default). So:
 *
 * - a session is valid while expire > now: its user is "online";
 * - the last request of a session was at expire - timeout: its user is
 *   "active" when that is within the last few minutes.
 *
 * Only counts are stored, never who was online. The users active on a day
 * are stored for a few weeks only (ActiveDay), to count the weekly and
 * monthly active users; they are recorded at every cron run, the counts
 * at the interval set in the module.
 */
class Sampler
{
    private const MUTEX = 'community-insights-sample';

    /** A cron run up to this many seconds early still takes the sample. */
    private const TOLERANCE = 30;

    /** Seconds looked back before the last run, for runs that overlap. */
    private const OVERLAP = 120;

    /** Rows per INSERT of the users active per day. */
    private const BATCH = 500;

    private Module $module;

    public function __construct(?Module $module = null)
    {
        $this->module = $module ?? Yii::$app->getModule('community-insights');
    }

    /**
     * Called after every "cron/run" (every minute): records the users
     * active since the last run and takes a sample when the interval set
     * in the module has passed since the last one.
     */
    public function sampleIfDue(?int $now = null): ?Sample
    {
        $now ??= time();
        if (!Yii::$app->mutex->acquire(self::MUTEX)) {
            // Another run is still at work: the next one (a minute later)
            // records what this one would have.
            return null;
        }
        try {
            $this->recordActiveDays($now);
            $last = (int)$this->module->settings->getUncached('lastSampleAt');
            if ($last > 0 && $now < $last + $this->module->getSampleInterval() * 60 - self::TOLERANCE) {
                return null;
            }

            return $this->sample($now);
        } finally {
            Yii::$app->mutex->release(self::MUTEX);
        }
    }

    /**
     * Takes a sample now: stores the counts of the sessions.
     */
    public function sample(?int $now = null): Sample
    {
        $now ??= time();
        $counts = $this->count($now);
        $this->checkSessionTimeout($counts['max_expire'], $now);

        $sample = new Sample();
        $sample->sampled_at = date('Y-m-d H:i:s', $now);
        $sample->sessions = $counts['sessions'];
        $sample->users = $counts['users'];
        $sample->active_users = $counts['active_users'];
        $sample->guests = $counts['guests'];
        $transaction = Yii::$app->db->beginTransaction();
        try {
            $sample->save(false);
            $this->module->settings->set('lastSampleAt', $now);
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return $sample;
    }

    /**
     * The counts at this moment, without storing them.
     *
     * @return array{sessions: int, users: int, active_users: int, guests: int, max_expire: int}
     */
    public function count(?int $now = null): array
    {
        $now ??= time();
        // Last request within the active minutes: expire - timeout >= now - minutes.
        $activeFrom = $now - $this->module->getActiveMinutes() * 60 + $this->module->getSessionTimeout();
        $row = (new Query())
            ->select([
                'sessions' => 'COUNT(*)',
                'users' => 'COUNT(DISTINCT user_id)',
                'active_users' => 'COUNT(DISTINCT CASE WHEN expire >= :active THEN user_id END)',
                'guests' => 'SUM(CASE WHEN user_id IS NULL THEN 1 ELSE 0 END)',
                'max_expire' => 'MAX(expire)',
            ])
            ->from('user_http_session')
            ->where(['>', 'expire', $now])
            ->addParams([':active' => $activeFrom])
            ->one();

        return [
            'sessions' => (int)($row['sessions'] ?? 0),
            'users' => (int)($row['users'] ?? 0),
            'active_users' => (int)($row['active_users'] ?? 0),
            'guests' => (int)($row['guests'] ?? 0),
            'max_expire' => (int)($row['max_expire'] ?? 0),
        ];
    }

    /**
     * The session timeout is read on the pages of the module (the console
     * does not know it). A session that expires later than now + timeout
     * proves a longer timeout: it was changed since. Taking it at once
     * keeps the active users right until an administrator opens the page.
     */
    private function checkSessionTimeout(int $maxExpire, int $now): void
    {
        $observed = $maxExpire - $now;
        if ($observed > $this->module->getSessionTimeout() + 60) {
            $this->module->settings->set('sessionTimeout', $observed);
        }
    }

    /**
     * Stores, for every user with a request since the last cron run, the
     * day of the last request. Run every minute, so that it sees the users
     * while their sessions are still valid (expired ones may be deleted by
     * the session garbage collector at any time) and a request just before
     * midnight is stored for its own day. After a pause of the cron jobs
     * it looks back one day at most.
     */
    private function recordActiveDays(int $now): void
    {
        $timeout = $this->module->getSessionTimeout();
        $last = (int)$this->module->settings->getUncached('lastActiveDaysAt');
        $since = $last > 0 && $last > $now - 86400 ? $last - self::OVERLAP : $now - 86400;
        $rows = (new Query())
            ->select(['user_id', 'expire'])
            ->from('user_http_session')
            ->where(['IS NOT', 'user_id', null])
            ->andWhere(['>=', 'expire', $since + $timeout])
            ->each(1000);

        // Every session counts: a user with two sessions (two devices) may
        // have made their last requests on two days.
        $days = [];
        foreach ($rows as $row) {
            $day = date('Y-m-d', min($now, (int)$row['expire'] - $timeout));
            $days[$day . '|' . $row['user_id']] = [$day, (int)$row['user_id']];
        }
        self::insertIgnore(ActiveDay::tableName(), ['day', 'user_id'], array_values($days));
        $this->module->settings->set('lastActiveDaysAt', $now);
    }

    /**
     * INSERT IGNORE of many rows (MySQL and MariaDB, the databases of
     * HumHub): rows already there are left as they are.
     *
     * @param array<int, array<int, mixed>> $rows
     */
    public static function insertIgnore(string $table, array $columns, array $rows): void
    {
        $db = Yii::$app->db;
        foreach (array_chunk($rows, self::BATCH) as $chunk) {
            $params = [];
            $sql = $db->getQueryBuilder()->batchInsert($table, $columns, $chunk, $params);
            $db->createCommand(preg_replace('/^INSERT INTO/', 'INSERT IGNORE INTO', $sql), $params)->execute();
        }
    }
}
