<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights;

use humhub\modules\communityInsights\permissions\ViewSpaceInsights;
use humhub\modules\communityInsights\services\Backfill;
use humhub\modules\space\models\Space;
use Throwable;
use Yii;
use yii\helpers\Url;

/**
 * Community Insights module.
 *
 * Settings (stored with the module settings):
 * - sampleInterval: minutes between two samples of the users online
 * - activeMinutes: a user with a request in the last N minutes counts as active
 * - sampleRetentionDays: days the samples are kept (the daily figures are kept for good)
 * - csvDelimiter: field separator of the CSV export
 * - recordDevices: note the devices and browsers of the signed-in users (1) or not (0, default)
 *
 * State (module settings too, never shown in the form):
 * - firstDay: day the module started recording; days before are rebuilt
 * - lastSampleAt: unix time of the last sample
 * - lastActiveDaysAt: unix time the active users were last recorded (every cron run)
 * - lastSnapshotAt: unix time of the last daily snapshot
 * - dayQueued: last day ended whose run was queued shortly after midnight (see Snapshot::queueIfDue())
 * - backfillAt: unix time the history was last rebuilt
 * - backfillQueuedAt, backfillStartedAt, backfillFailedAt, backfillAgain: state of the rebuild (see Backfill)
 * - devicesSince: first day with devices recorded (see Devices)
 * - sessionTimeout: session timeout of the web application, read on the module page
 * - sessionHandler: class of the session component of the web application
 *
 * Disabling the module drops its tables (migrations/uninstall.php) and its
 * settings: the history recorded so far is lost.
 */
class Module extends \humhub\components\Module
{
    public const SAMPLE_INTERVALS = [5, 10, 15, 30, 60];
    public const DEFAULT_SAMPLE_INTERVAL = 10;
    public const DEFAULT_ACTIVE_MINUTES = 5;
    public const DEFAULT_SAMPLE_RETENTION_DAYS = 90;
    public const MIN_SAMPLE_RETENTION_DAYS = 7;
    public const MAX_SAMPLE_RETENTION_DAYS = 730;
    public const CSV_DELIMITERS = [',', ';'];

    /** Session timeout assumed until the one of the web application is known: a longer one is then found from the sessions (see Sampler). */
    public const DEFAULT_SESSION_TIMEOUT = 1400;

    /**
     * Days the list of the users active per day is kept: the monthly active
     * users need the last 30 days, also for the days the daily run fills
     * later ($catchUpDays). Only the daily counts are kept longer.
     */
    public int $activeDayRetentionDays = 62;

    /**
     * Days the kinds of device of each user are kept: the tables of the
     * last 30 days need them, plus a margin for the daily run. Only the
     * daily counts are kept longer.
     */
    public int $deviceDayRetentionDays = 35;

    /**
     * Seconds the activity by space, the spaces to follow (Spaces tab) and
     * the answers to the content (Content tab), and what was written in
     * a space (its statistics), are kept in the cache of
     * HumHub before they are read again; 0 reads them at every page.
     */
    public int $spaceRankingCacheSeconds = 300;

    /**
     * Days the daily run goes back to fill days it missed (cron jobs not
     * running). Older days are filled by the rebuild of the history only.
     */
    public int $catchUpDays = 31;

    /**
     * Most content types shown as separate series in a chart; the others
     * are summed up as "Other".
     */
    public int $maxChartSeries = 6;

    public function getSampleInterval(): int
    {
        $value = (int)$this->settings->get('sampleInterval', self::DEFAULT_SAMPLE_INTERVAL);

        return in_array($value, self::SAMPLE_INTERVALS, true) ? $value : self::DEFAULT_SAMPLE_INTERVAL;
    }

    public function getActiveMinutes(): int
    {
        return min(60, max(1, (int)$this->settings->get('activeMinutes', self::DEFAULT_ACTIVE_MINUTES)));
    }

    public function getSampleRetentionDays(): int
    {
        return min(self::MAX_SAMPLE_RETENTION_DAYS, max(self::MIN_SAMPLE_RETENTION_DAYS,
            (int)$this->settings->get('sampleRetentionDays', self::DEFAULT_SAMPLE_RETENTION_DAYS)));
    }

    public function getCsvDelimiter(): string
    {
        $value = (string)$this->settings->get('csvDelimiter', ',');

        return in_array($value, self::CSV_DELIMITERS, true) ? $value : ',';
    }

    /**
     * Seconds a session of the web application lives after its last
     * request. The console (cron jobs) cannot read it, so the module page
     * stores the value of the web application.
     */
    public function getSessionTimeout(): int
    {
        $value = (int)$this->settings->get('sessionTimeout', self::DEFAULT_SESSION_TIMEOUT);

        return $value > 0 ? $value : self::DEFAULT_SESSION_TIMEOUT;
    }

    /**
     * The day the module started recording (Y-m-d); today until
     * startRecording() stores it. Days before it can only be rebuilt from
     * the creation dates kept by HumHub.
     */
    public function getFirstDay(): string
    {
        $day = $this->settings->get('firstDay');

        return is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1 ? $day : date('Y-m-d');
    }

    /**
     * Stores the day the module started recording, unless already stored.
     * Called when the module is enabled and by the daily run (in case the
     * setting was lost).
     */
    public function startRecording(): void
    {
        $day = $this->settings->get('firstDay');
        if (is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1) {
            return;
        }
        // A module enabled before this setting existed has measured rows
        // already: their oldest day is the true start of the recording.
        // A fresh module has none, and starts today.
        $measured = (new \yii\db\Query())
            ->from(\humhub\modules\communityInsights\models\DailyValue::tableName())
            ->where(['source' => \humhub\modules\communityInsights\models\DailyValue::SOURCE_MEASURED])
            ->min('day');
        $this->settings->set('firstDay', $measured !== null && $measured !== false ? (string)$measured : date('Y-m-d'));
    }

    /**
     * Enabling the module starts recording and queues the rebuild of the
     * history, so that the charts are filled from the first page view.
     *
     * @inheritdoc
     */
    public function enable()
    {
        $result = parent::enable();
        if ($result !== false) {
            try {
                $this->startRecording();
                Backfill::queue($this, false);
            } catch (Throwable $e) {
                Yii::error($e, 'community-insights');
            }
        }

        return $result;
    }

    /**
     * @inheritdoc
     */
    public function getDescription()
    {
        return Yii::t('CommunityInsightsModule.base', 'Statistics of the community over time: users online, active users, users, spaces, content and files, with export.');
    }

    /**
     * The statistics of a space, set in the permissions of each space.
     *
     * @inheritdoc
     */
    public function getPermissions($contentContainer = null)
    {
        return $contentContainer instanceof Space ? [new ViewSpaceInsights()] : [];
    }

    /**
     * @inheritdoc
     */
    public function getConfigUrl()
    {
        return Url::to(['/community-insights/admin', 'tab' => 'settings']);
    }
}
