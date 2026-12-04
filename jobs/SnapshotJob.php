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
 * The daily run of the module, queued by the daily cron job. Rebuilds the
 * history first when that was never done (the job queued on installation
 * failed or the queue was emptied).
 */
class SnapshotJob extends LongRunningActiveJob
{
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
            if ((int)$module->settings->getUncached('backfillAt') === 0) {
                (new Backfill($module))->run();
            }
            (new Snapshot($module))->run();
        } catch (Throwable $e) {
            Yii::error($e, 'community-insights');
        }
    }
}
