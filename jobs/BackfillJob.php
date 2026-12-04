<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\jobs;

use humhub\modules\communityInsights\Module;
use humhub\modules\communityInsights\services\Backfill;
use humhub\modules\communityInsights\services\Snapshot;
use humhub\modules\queue\LongRunningActiveJob;
use Throwable;
use Yii;

/**
 * Rebuilds the history from the creation dates of HumHub, queued when the
 * module is enabled and from the settings tab. Records the totals of today
 * too when nothing was recorded yet, so that the page has figures at once.
 */
class BackfillJob extends LongRunningActiveJob
{
    /** Delete the rebuilt values first and rebuild them. */
    public bool $replace = false;

    /**
     * @inheritdoc
     */
    public function run()
    {
        try {
            $module = Yii::$app->getModule('community-insights');
            if (!$module instanceof Module) {
                return;
            }
            (new Backfill($module))->run($this->replace);
            if ((int)$module->settings->getUncached('lastSnapshotAt') === 0) {
                (new Snapshot($module))->run();
            }
        } catch (Throwable $e) {
            Yii::error($e, 'community-insights');
        }
    }
}
