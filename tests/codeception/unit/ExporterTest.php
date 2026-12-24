<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\communityInsights\models\DailyValue;
use humhub\modules\communityInsights\services\Exporter;
use humhub\modules\communityInsights\services\Metrics;
use humhub\modules\communityInsights\services\Report;
use humhub\modules\communityInsights\services\Snapshot;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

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
        $this->assertMatchesRegularExpression('/^community-insights-spaces-30d-\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}\.csv$/', $file['name']);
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

    public function testTheNameSaysWhatItIsOnceAndTheTimeToTheSecond(): void
    {
        $now = strtotime('2026-03-10 09:05:07');
        foreach ([
            ['all', 'all', 'community-insights-all-2026-03-10_09-05-07.xlsx'],
            ['all', '30d', 'community-insights-all-30d-2026-03-10_09-05-07.xlsx'],
            [Report::TAB_USERS, 'all', 'community-insights-users-all-2026-03-10_09-05-07.xlsx'],
            [Report::TAB_USERS, '2026-01-01_2026-01-31', 'community-insights-users-2026-01-01_2026-01-31-2026-03-10_09-05-07.xlsx'],
        ] as [$tab, $range, $name]) {
            $file = (new Exporter($this->module()))->export($tab, $range, Exporter::FORMAT_XLSX, $now);
            unlink($file['path']);
            $this->assertSame($name, $file['name']);
        }
    }

    public function testTheRebuiltValuesAreOrangeAndTheLegendSaysIt(): void
    {
        $now = strtotime('2026-03-10 19:00:00');
        $this->module()->settings->set('firstDay', '2026-03-05');
        $this->module()->settings->set('lastCompletedDay', '2026-03-09');
        // Rebuilt until March 4, with nothing on the 2 and 3; measured from the 5.
        $this->value('2026-03-01', Metrics::CONTENT_NEW, 3, 'post', DailyValue::SOURCE_REBUILT);
        $this->value('2026-03-04', Metrics::CONTENT_NEW, 2, 'post', DailyValue::SOURCE_REBUILT);
        $this->value('2026-03-06', Metrics::CONTENT_NEW, 4, 'post');
        $this->value('2026-03-01', Metrics::CONTENT_TOTAL, 3, 'post', DailyValue::SOURCE_REBUILT);
        $this->value('2026-03-04', Metrics::CONTENT_TOTAL, 5, 'post', DailyValue::SOURCE_REBUILT);
        $this->value('2026-03-06', Metrics::CONTENT_TOTAL, 9, 'post');

        $book = $this->book(Report::TAB_CONTENT, '2026-02-25_2026-03-09', $now);
        $data = $book->getSheet(0);
        $header = $data->rangeToArray('A1:Z1')[0];
        $new = array_search('New content by type: ' . Metrics::contentTypeLabel('post'), $header, true);
        $new = $new === false ? array_search('New content by type', $header, true) : $new;
        $this->assertNotFalse($new, json_encode($header));
        $orange = $values = [];
        foreach (range(2, 14) as $row) {
            $day = Date::excelToDateTimeObject($data->getCell('A' . $row)->getValue())->format('m-d');
            $values[$day] = $data->getCell([$new + 1, $row])->getValue();
            $orange[$day] = $this->isOrange($data, $new + 1, $row);
            $this->assertFalse($this->isOrange($data, 1, $row), 'The day is not a value');
        }
        // A 0 of a rebuilt day too, an empty cell not.
        $this->assertSame(['03-01', '03-02', '03-03', '03-04'], array_keys(array_filter($orange)));
        $this->assertSame([null, 3, 0, 0, 2, 0, 4], array_values(array_intersect_key($values, array_flip(['02-28', '03-01', '03-02', '03-03', '03-04', '03-05', '03-06']))));

        // In the table: the total is measured, the sum of the period partly rebuilt.
        $table = $book->getSheetByName('Content by type');
        $this->assertSame([9, 9], [$table->getCell('B2')->getValue(), $table->getCell('C2')->getValue()]);
        $this->assertSame([false, false, true], [$this->isOrange($table, 1, 2), $this->isOrange($table, 2, 2), $this->isOrange($table, 3, 2)]);

        $this->assertLegend($book->getSheetByName('Notes'), 'There are rebuilt values.');
        $all = $this->book('all', '2026-02-25_2026-03-09', $now);
        $this->assertLegend($all->getSheetByName('Guide'), 'There are rebuilt values.');
        $this->assertLegend($all->getSheetByName('Notes'), 'There are rebuilt values.');
        // Only recorded days: nothing is orange but the legend.
        $book = $this->book(Report::TAB_CONTENT, '2026-03-06_2026-03-09', $now);
        $this->assertLegend($book->getSheetByName('Notes'), 'There are no rebuilt values.');
        $this->assertFalse($this->isOrange($book->getSheet(0), $new + 1, 3));
    }

    public function testARebuildOfTheHistoryChangesTheExportsButNotTheRecordedValues(): void
    {
        $now = strtotime('2026-03-10 19:00:00');
        $this->module()->settings->set('firstDay', '2026-03-05');
        $this->module()->settings->set('lastCompletedDay', '2026-03-09');
        $this->value('2026-03-01', Metrics::SPACES_NEW, 3, '', DailyValue::SOURCE_REBUILT);
        $this->value('2026-03-06', Metrics::SPACES_NEW, 4);
        $read = function (string $tab, string $sheet) use ($now): array {
            $rows = $this->book($tab, '2026-02-25_2026-03-09', $now)->getSheetByName($sheet)->toArray(null, true, false);

            return array_column($rows, array_search('New spaces', $rows[0], true));
        };
        $before = [$read(Report::TAB_SPACES, 'Data'), $read('all', 'Spaces - Data')];
        $this->assertSame($before[0], $before[1]);
        $this->assertSame([3, 4], [$before[0][5], $before[0][10]]);
        // What a new rebuild finds: one was deleted in the meantime.
        DailyValue::updateAll(['value' => 2], ['day' => '2026-03-01', 'metric' => Metrics::SPACES_NEW]);
        $after = [$read(Report::TAB_SPACES, 'Data'), $read('all', 'Spaces - Data')];
        $this->assertSame($after[0], $after[1]);
        $this->assertSame([2, 4], [$after[0][5], $after[0][10]]);
    }

    private function book(string $tab, string $range, int $now): Spreadsheet
    {
        $file = (new Exporter($this->module()))->export($tab, $range, Exporter::FORMAT_XLSX, $now);
        $book = IOFactory::load($file['path']);
        unlink($file['path']);

        return $book;
    }

    private function isOrange(Worksheet $sheet, int $column, int $row): bool
    {
        $fill = $sheet->getStyle([$column, $row])->getFill();

        return $fill->getFillType() === Fill::FILL_SOLID && $fill->getStartColor()->getARGB() === 'FFFFE0B2';
    }

    private function assertLegend(Worksheet $sheet, string $inThisFile): void
    {
        $rows = array_column($sheet->toArray(), null, 0);
        $row = array_search('Orange background', array_column($sheet->toArray(), 0), true) + 1;
        $this->assertTrue($this->isOrange($sheet, 1, $row));
        $this->assertStringContainsString('can change it', $rows['Orange background'][1]);
        $this->assertSame($inThisFile, $rows['In this file'][1]);
    }

    public function testAllTabsGoToOneWorkbookAndCsvBecomesExcel(): void
    {
        $file = (new Exporter($this->module()))->export('all', '30d', Exporter::FORMAT_CSV);
        $book = IOFactory::load($file['path']);
        unlink($file['path']);

        $names = $book->getSheetNames();
        $this->assertSame('Guide', $names[0]);
        // The guide describes every tab and every sheet of the file, with a
        // link that opens it.
        $guide = $book->getSheet(0);
        $rows = array_column($guide->toArray(), null, 0);
        foreach (Report::tabLabels() as $label) {
            $this->assertNotEmpty($rows[$label][1] ?? null, $label);
        }
        $links = [];
        foreach ($guide->getRowIterator() as $row) {
            $cell = $guide->getCell('A' . $row->getRowIndex());
            if ($cell->hasHyperlink()) {
                $this->assertSame("sheet://'" . $cell->getValue() . "'!A1", $cell->getHyperlink()->getUrl());
                $links[] = $cell->getValue();
            }
        }
        $this->assertSame(array_slice($names, 1), $links);
        foreach ($links as $name) {
            $this->assertNotEmpty($rows[$name][1], "No text for the sheet $name: see ExportGuide::sheet()");
            $this->assertNotEmpty($rows[$name][2], "No days for the sheet $name: see ExportGuide::sheet()");
        }
        $this->assertNotEmpty($rows['Stickiness'][2] ?? null);
        // What the guide says is not repeated in the notes.
        $notes = array_column($book->getSheetByName('Notes')->toArray(), 0);
        $this->assertContains('Recording since', $notes);
        $this->assertNotContains('Privacy', $notes);
        $this->assertContains('Overview - Data', $names);
        $this->assertContains('Online - Week', $names);
        $this->assertContains('Notes', $names);
        $this->assertStringEndsWith('.xlsx', $file['name']);
        foreach ($names as $name) {
            $this->assertLessThanOrEqual(31, mb_strlen($name));
        }
    }
}
