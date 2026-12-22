<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\communityInsights\commands\InsightsController;
use humhub\modules\communityInsights\models\Sample;
use humhub\modules\communityInsights\services\Metrics;
use Yii;
use yii\console\ExitCode;

/**
 * php yii community-insights/{status,sample,snapshot,backfill,export}
 */
class ConsoleCommandsTest extends InsightsTestCase
{
    public function testStatus(): void
    {
        $console = $this->console();

        $this->assertSame(ExitCode::OK, $console->actionStatus());

        $this->assertStringContainsString('Last sample:     never', $console->out);
        $this->assertMatchesRegularExpression('/users\s+\d+/', $console->out);
    }

    public function testSampleSnapshotAndBackfill(): void
    {
        $console = $this->console();

        $this->assertSame(ExitCode::OK, $console->actionSample());
        $this->assertSame(1, (int)Sample::find()->count());

        $this->assertSame(ExitCode::OK, $console->actionSnapshot());
        $this->assertStringContainsString('completedDays', $console->out);
        $this->assertNotNull($this->stored(date('Y-m-d'), Metrics::USERS_TOTAL));

        $this->assertSame(ExitCode::OK, $console->actionBackfill());
        $this->assertMatchesRegularExpression('/days\s+\d+/', $console->out);
    }

    public function testExportOfTwoDatesAndOfAWrongRange(): void
    {
        $target = Yii::getAlias('@runtime/community-insights-test.csv');
        $console = $this->console();
        $console->tab = 'users';
        $console->format = 'csv';
        $console->output = $target;
        $console->range = '2026-01-01_2026-01-10';
        $this->assertSame(ExitCode::OK, $console->actionExport());
        // The header and ten days.
        $this->assertCount(11, file($target));
        unlink($target);

        $console->range = '2026-02-31_2026-03-10';
        $this->assertSame(ExitCode::USAGE, $console->actionExport());
        $this->assertFileDoesNotExist($target);
    }

    public function testExportWritesTheFile(): void
    {
        $target = Yii::getAlias('@runtime/community-insights-test.csv');
        @unlink($target);
        $console = $this->console();
        $console->tab = 'users';
        $console->format = 'csv';
        $console->output = $target;

        $this->assertSame(ExitCode::OK, $console->actionExport());

        $this->assertFileExists($target);
        $this->assertStringContainsString('Period start', file_get_contents($target));
        unlink($target);
    }

    private function console(): InsightsController
    {
        return new class ('community-insights', $this->module()) extends InsightsController {
            public string $out = '';

            public function stdout($string)
            {
                $this->out .= $string;

                return strlen($string);
            }

            public function stderr($string)
            {
                $this->out .= $string;

                return strlen($string);
            }
        };
    }
}
