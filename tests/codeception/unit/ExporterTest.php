<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\communityInsights\services\Exporter;
use humhub\modules\communityInsights\services\Metrics;
use humhub\modules\communityInsights\services\Report;
use humhub\modules\communityInsights\services\Snapshot;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;

/**
 * CSV and Excel export, and the data of every tab.
 */
class ExporterTest extends InsightsTestCase
{
    public function testEveryTabHasData(): void
    {
        (new Snapshot($this->module()))->run();
        $report = new Report('30d', $this->module());

        foreach (Report::TABS as $tab) {
            $data = $report->tab($tab);
            if ($tab === Report::TAB_INTERACTIONS) {
                // No mail, reportcontent or friendships on the test platform: only the reasons.
                $this->assertNotEmpty($data['alerts'], $tab);
                continue;
            }
            $this->assertNotEmpty($data['kpis'], $tab);
            $this->assertNotEmpty($data['charts'], $tab);
            foreach ($data['charts'] as $chart) {
                foreach ($chart['series'] as $series) {
                    $this->assertCount(count($chart['labels']), $series['values'], $tab . ' ' . $chart['id']);
                }
            }
        }
        $this->assertSame(7, count($report->tab(Report::TAB_ONLINE)['heatmap']['rows']));
    }

    public function testCsvHasOneRowPerPeriodWithBomAndTheSeparatorOfTheSettings(): void
    {
        $this->module()->settings->set('csvDelimiter', ';');
        $this->value(date('Y-m-d'), Metrics::SPACES_TOTAL, 42);

        $file = (new Exporter($this->module()))->export(Report::TAB_SPACES, '30d', Exporter::FORMAT_CSV);
        $csv = file_get_contents($file['path']);
        unlink($file['path']);

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $lines = array_values(array_filter(explode("\r\n", substr($csv, 3))));
        $this->assertCount(31, $lines);
        $this->assertSame('Period start;Spaces;New spaces;Rebuilt (1: from the creation dates kept by HumHub);In progress (1: the period has not ended)', $lines[0]);
        $this->assertSame(date('Y-m-d') . ';42;;0;0', end($lines));
        $this->assertMatchesRegularExpression('/^community-insights-spaces-30d-\d{4}-\d{2}-\d{2}\.csv$/', $file['name']);
    }

    public function testExcelHasDatesNumbersTablesAndNotes(): void
    {
        $this->value(date('Y-m-d'), Metrics::FILES_SIZE, 123456, 'image');

        $file = (new Exporter($this->module()))->export(Report::TAB_FILES, '90d', Exporter::FORMAT_XLSX);
        $book = IOFactory::load($file['path']);
        unlink($file['path']);

        $this->assertSame(['Data', 'Files by type', 'Notes'], $book->getSheetNames());
        $data = $book->getSheet(0);
        $this->assertSame('Storage used by files (bytes)', $data->getCell('B1')->getValue());
        $this->assertTrue(Date::isDateTime($data->getCell('A2')));
        $this->assertSame(123456, (int)$data->getCell('B91')->getValue());
        $this->assertStringEndsWith('.xlsx', $file['name']);
    }

    public function testAllTabsGoToOneWorkbookAndCsvBecomesExcel(): void
    {
        $file = (new Exporter($this->module()))->export('all', '30d', Exporter::FORMAT_CSV);
        $book = IOFactory::load($file['path']);
        unlink($file['path']);

        $names = $book->getSheetNames();
        $this->assertSame('Guide', $names[0]);
        // The guide describes every tab.
        $guide = array_column($book->getSheet(0)->toArray(), 0);
        foreach (Report::tabLabels() as $label) {
            $this->assertContains($label, $guide);
        }
        $this->assertContains('Overview - Data', $names);
        $this->assertContains('Online - Week', $names);
        $this->assertContains('Notes', $names);
        $this->assertStringEndsWith('.xlsx', $file['name']);
        foreach ($names as $name) {
            $this->assertLessThanOrEqual(31, mb_strlen($name));
        }
    }
}
