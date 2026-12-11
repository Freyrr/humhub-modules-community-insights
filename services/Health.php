<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\communityInsights\Module;
use Yii;
use yii\web\DbSession;

/**
 * Warnings for the module page: figures that are missing because the cron
 * jobs, the queue or the sessions do not work as the module needs.
 */
class Health
{
    /** A daily run older than this means the daily cron job or the queue do not run. */
    public const STALE_SNAPSHOT_HOURS = 48;

    private Module $module;

    public function __construct(?Module $module = null)
    {
        $this->module = $module ?? Yii::$app->getModule('community-insights');
    }

    /**
     * Called on the pages of the module, in the web application: stores the
     * session timeout and the session class, which the cron jobs (console)
     * cannot read.
     */
    public function recordWebSession(): void
    {
        $timeout = Yii::$app->user->authTimeout ?? null;
        if (is_int($timeout) && $timeout > 0 && (int)$this->module->settings->get('sessionTimeout') !== $timeout) {
            $this->module->settings->set('sessionTimeout', $timeout);
        }
        $class = get_class(Yii::$app->session);
        if ($this->module->settings->get('sessionHandler') !== $class) {
            $this->module->settings->set('sessionHandler', $class);
        }
    }

    /**
     * @return array<int, array{level: string, text: string}> level: warning or info
     */
    public function warnings(?int $now = null): array
    {
        $now ??= time();
        $warnings = [];
        $settings = $this->module->settings;

        $handler = $settings->get('sessionHandler');
        if (is_string($handler) && class_exists($handler) && !is_a($handler, DbSession::class, true)) {
            $warnings[] = ['level' => 'warning', 'text' => Yii::t('CommunityInsightsModule.base',
                'HumHub keeps its sessions outside the database ({class}): users online and active users cannot be counted. The other figures are not affected.',
                ['class' => $handler])];
        }

        $installed = strtotime($this->module->getFirstDay());
        $lastSample = (int)$settings->getUncached('lastSampleAt');
        $sampleLimit = 3 * $this->module->getSampleInterval() * 60 + 300;
        if (($lastSample === 0 && $now - $installed > 86400) || ($lastSample > 0 && $now - $lastSample > $sampleLimit)) {
            $warnings[] = ['level' => 'warning', 'text' => $lastSample === 0
                ? Yii::t('CommunityInsightsModule.base', 'No sample of the users online has been taken yet. Check that the cron job of HumHub (php yii cron/run) runs every minute.')
                : Yii::t('CommunityInsightsModule.base', 'No sample of the users online since {date}. Check that the cron job of HumHub (php yii cron/run) runs every minute.',
                    ['date' => Yii::$app->formatter->asDatetime($lastSample, 'short')])];
        }

        $lastSnapshot = (int)$settings->getUncached('lastSnapshotAt');
        if (($lastSnapshot === 0 && $now - $installed > 2 * 86400) || ($lastSnapshot > 0 && $now - $lastSnapshot > self::STALE_SNAPSHOT_HOURS * 3600)) {
            $warnings[] = ['level' => 'warning', 'text' => Yii::t('CommunityInsightsModule.base',
                'The daily figures have not been recorded for more than {hours} hours. Check that the cron jobs and the queue worker of HumHub run.',
                ['hours' => self::STALE_SNAPSHOT_HOURS])];
        }

        $rebuild = Backfill::state($this->module, $now);
        if ($rebuild['state'] === Backfill::STATE_FAILED) {
            $warnings[] = ['level' => 'warning', 'text' => Yii::t('CommunityInsightsModule.base',
                'The rebuild of the history failed on {date}: the error was logged. Rebuild it again from the settings.',
                ['date' => Yii::$app->formatter->asDatetime($rebuild['since'], 'short')])];
        } elseif ($rebuild['state'] !== Backfill::STATE_IDLE || (int)$settings->getUncached('backfillAt') === 0) {
            $warnings[] = ['level' => 'info', 'text' => Yii::t('CommunityInsightsModule.base',
                'The history before the installation is being rebuilt by the queue of HumHub. The charts fill up when it is done.')];
        }

        return $warnings;
    }
}
