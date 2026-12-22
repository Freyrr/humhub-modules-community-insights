<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\commands;

use humhub\modules\communityInsights\Module;
use humhub\modules\communityInsights\services\Backfill;
use humhub\modules\communityInsights\services\Exporter;
use humhub\modules\communityInsights\services\Sampler;
use humhub\modules\communityInsights\services\Series;
use humhub\modules\communityInsights\services\Snapshot;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Console commands of the module.
 *
 * Usage:
 *   php yii community-insights/status
 *   php yii community-insights/sample
 *   php yii community-insights/snapshot
 *   php yii community-insights/backfill [--replace=1]
 *   php yii community-insights/export --tab=all --range=1y --format=xlsx --output=/path/file.xlsx
 *   php yii community-insights/export --range=2026-01-01_2026-03-31
 */
class InsightsController extends Controller
{
    public $defaultAction = 'status';

    public bool $replace = false;
    public string $tab = 'all';
    public string $range = Series::RANGE_30D;
    public string $format = Exporter::FORMAT_XLSX;
    public string $output = '';

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), match ($actionID) {
            'backfill' => ['replace'],
            'export' => ['tab', 'range', 'format', 'output'],
            default => [],
        });
    }

    public function actionStatus(): int
    {
        $module = $this->getModule();
        $settings = $module->settings;
        $time = static fn($value) => (int)$value > 0 ? date('Y-m-d H:i', (int)$value) : 'never';
        $this->stdout('Recording since: ' . $module->getFirstDay() . PHP_EOL);
        $this->stdout('Sample interval: ' . $module->getSampleInterval() . ' minutes' . PHP_EOL);
        $this->stdout('Last sample:     ' . $time($settings->getUncached('lastSampleAt')) . PHP_EOL);
        $this->stdout('Last daily run:  ' . $time($settings->getUncached('lastSnapshotAt')) . PHP_EOL);
        $this->stdout('History rebuilt: ' . $time($settings->getUncached('backfillAt')) . PHP_EOL);
        $counts = (new Sampler($module))->count();
        unset($counts['max_expire']);
        foreach ($counts as $name => $value) {
            $this->stdout(str_pad($name, 17) . $value . PHP_EOL);
        }

        return ExitCode::OK;
    }

    /** Takes a sample of the users online now. */
    public function actionSample(): int
    {
        $sample = (new Sampler($this->getModule()))->sample();
        $this->stdout(sprintf("%s users %d, active %d, guests %d, sessions %d\n",
            $sample->sampled_at, $sample->users, $sample->active_users, $sample->guests, $sample->sessions));

        return ExitCode::OK;
    }

    /** Runs what the daily cron job runs. */
    public function actionSnapshot(): int
    {
        $result = (new Snapshot($this->getModule()))->run();
        if ($result === null) {
            $this->stdout('Another run is in progress.' . PHP_EOL);
            return ExitCode::OK;
        }
        foreach ($result as $name => $value) {
            $this->stdout(str_pad($name, 18) . $value . PHP_EOL);
        }

        return ExitCode::OK;
    }

    /** Rebuilds the history from the creation dates of HumHub. */
    public function actionBackfill(): int
    {
        $result = (new Backfill($this->getModule()))->run($this->replace);
        if ($result === null) {
            $this->stdout('Another rebuild is in progress: it will start over at its end, to include the latest data.' . PHP_EOL);
            return ExitCode::OK;
        }
        foreach ($result as $name => $value) {
            $this->stdout(str_pad($name, 8) . $value . PHP_EOL);
        }

        return ExitCode::OK;
    }

    /** Exports the figures to CSV or Excel. */
    public function actionExport(): int
    {
        if (!Series::isValid($this->range)) {
            $this->stderr('Unknown range: use ' . implode(', ', Series::RANGES) . ' or two dates like 2026-01-01_2026-03-31.' . PHP_EOL);
            return ExitCode::USAGE;
        }
        // No user is signed in: who runs the console sees every space.
        $file = (new Exporter($this->getModule()))->export($this->tab, $this->range, $this->format, null, true);
        $target = $this->output !== '' ? $this->output : $file['name'];
        if (!rename($file['path'], $target)) {
            $this->stderr('Cannot write ' . $target . PHP_EOL);
            return ExitCode::CANTCREAT;
        }
        $this->stdout($target . PHP_EOL);

        return ExitCode::OK;
    }

    private function getModule(): Module
    {
        /** @var Module $module */
        $module = \Yii::$app->getModule('community-insights');

        return $module;
    }
}
