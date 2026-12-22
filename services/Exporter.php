<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\communityInsights\Module;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Csv;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Yii;
use yii\helpers\FileHelper;

/**
 * Exports the figures of a tab, or of all tabs, to CSV or Excel, with
 * PhpSpreadsheet (shipped with HumHub).
 *
 * - CSV: one table, one row per period (day, week or month), one column per
 *   series of the charts of the tab, raw values (bytes for sizes), UTF-8
 *   with BOM, separator set in the module.
 * - Excel: the same table with real dates and numbers, plus a sheet per
 *   table of the tab (users by status...), the last 24 hours and the
 *   weekly pattern of the users online, and a sheet of notes. "All tabs"
 *   puts every tab in the same workbook.
 *
 * Only aggregated figures are exported, never data of a single user.
 */
class Exporter
{
    /** Name of the files written before they are sent. */
    private const TEMP_PREFIX = 'community-insights-export-';

    public const FORMAT_CSV = 'csv';
    public const FORMAT_XLSX = 'xlsx';

    private Module $module;

    public function __construct(?Module $module = null)
    {
        $this->module = $module ?? Yii::$app->getModule('community-insights');
    }

    /**
     * Writes the export to a temporary file.
     *
     * @param string $tab a tab of Report::TABS, or "all" (Excel only)
     * @param bool $allSpaces list the private spaces too (see Report)
     * @return array{path: string, name: string} the file and the name to give it
     */
    public function export(string $tab, string $range, string $format, ?int $now = null, bool $allSpaces = false): array
    {
        $format = $format === self::FORMAT_XLSX || $tab === 'all' ? self::FORMAT_XLSX : self::FORMAT_CSV;
        $report = new Report($range, $this->module, $now, $allSpaces);
        $tabs = $tab === 'all' ? Report::TABS : [in_array($tab, Report::TABS, true) ? $tab : Report::TAB_OVERVIEW];

        $spreadsheet = new Spreadsheet();
        $spreadsheet->removeSheetByIndex(0);
        $spreadsheet->getProperties()
            ->setCreator('HumHub Community Insights')
            ->setTitle('Community Insights');
        $labels = Report::tabLabels();
        if ($format === self::FORMAT_XLSX && count($tabs) > 1) {
            $this->guideSheet($spreadsheet, $report, $labels);
        }
        foreach ($tabs as $one) {
            $data = $report->tab($one);
            $prefix = count($tabs) > 1 ? $labels[$one] . ' - ' : '';
            $this->dataSheet($spreadsheet, $prefix . Yii::t('CommunityInsightsModule.base', 'Data'), $data['charts'], $format);
            if ($data['charts'] === [] && !empty($data['alerts'])) {
                // Nothing to export (modules not installed): the reasons instead.
                $sheet = $this->addSheet($spreadsheet, $prefix . Yii::t('CommunityInsightsModule.base', 'Data'));
                foreach ($data['alerts'] as $i => $alert) {
                    $this->writeRow($sheet, $i + 1, [$alert['text']]);
                }
            }
            if ($format === self::FORMAT_XLSX) {
                foreach ($data['tables'] as $table) {
                    $this->tableSheet($spreadsheet, $prefix . $table['title'], $table);
                }
                foreach ($data['charts'] as $chart) {
                    if ($chart['ownAxis']) {
                        $this->dataSheet($spreadsheet, $prefix . $chart['title'], [array_merge($chart, ['ownAxis' => false])], $format, true);
                    }
                }
                if (isset($data['heatmap'])) {
                    $this->heatmapSheet($spreadsheet, $prefix . $data['heatmap']['sheet'], $data['heatmap']);
                }
            }
        }
        if ($format === self::FORMAT_XLSX) {
            $this->notesSheet($spreadsheet, $report, in_array(Report::TAB_INTERACTIONS, $tabs, true), in_array(Report::TAB_CONTENT, $tabs, true));
        }
        $spreadsheet->setActiveSheetIndex(0);

        $dir = $this->tempDir();
        $this->deleteStaleFiles($dir);
        $path = $dir . DIRECTORY_SEPARATOR . self::TEMP_PREFIX . bin2hex(random_bytes(8));
        if ($format === self::FORMAT_CSV) {
            (new Csv($spreadsheet))
                ->setDelimiter($this->module->getCsvDelimiter())
                ->setUseBOM(true)
                // Quotes only around values that need them.
                ->setEnclosureRequired(false)
                ->setLineEnding("\r\n")
                ->save($path);
        } else {
            (new Xlsx($spreadsheet))->save($path);
        }
        $spreadsheet->disconnectWorksheets();

        return [
            'path' => $path,
            'name' => sprintf('community-insights-%s-%s-%s.%s', $tab === 'all' ? 'all' : $tabs[0], $report->series->range, date('Y-m-d', $now ?? time()), $format),
        ];
    }

    /**
     * One row per period, one column per series of the charts (charts with
     * their own axis, like the last 24 hours, are left out unless they are
     * the only chart).
     */
    private function dataSheet(Spreadsheet $spreadsheet, string $title, array $charts, string $format, bool $times = false): void
    {
        $charts = array_values(array_filter($charts, static fn(array $chart) => !$chart['ownAxis']));
        if ($charts === []) {
            return;
        }
        $sheet = $this->addSheet($spreadsheet, $title);
        $header = [$times ? Yii::t('CommunityInsightsModule.base', 'Time') : Yii::t('CommunityInsightsModule.base', 'Period start')];
        $columns = [];
        $seen = [];
        foreach ($charts as $chart) {
            foreach ($chart['series'] as $series) {
                $name = count($chart['series']) === 1 ? $chart['title'] : $chart['title'] . ': ' . $series['label'];
                if ($chart['unit'] === Metrics::UNIT_BYTES) {
                    $name .= ' (' . Yii::t('CommunityInsightsModule.base', 'bytes') . ')';
                }
                // The same series in two charts (users in the overview) once.
                if (isset($seen[$name])) {
                    continue;
                }
                $seen[$name] = true;
                $header[] = $name;
                $columns[] = $series;
            }
        }
        // Self-explaining headers: a CSV file has no notes.
        $header[] = Yii::t('CommunityInsightsModule.base', 'Rebuilt (1: from the creation dates kept by HumHub)');
        $header[] = Yii::t('CommunityInsightsModule.base', 'In progress (1: the period has not ended)');
        $this->writeRow($sheet, 1, $header);
        $this->styleHeader($sheet);

        foreach ($charts[0]['keys'] as $i => $key) {
            $row = [$format === self::FORMAT_XLSX ? Date::stringToExcel($key) : $key];
            $rebuilt = false;
            foreach ($columns as $series) {
                $row[] = $series['values'][$i] ?? null;
                $rebuilt = $rebuilt || ($series['rebuilt'][$i] ?? false);
            }
            $row[] = $rebuilt ? 1 : 0;
            $incomplete = false;
            foreach ($charts as $chart) {
                $incomplete = $incomplete || $i === ($chart['incomplete'] ?? -1);
            }
            $row[] = $incomplete ? 1 : 0;
            $this->writeRow($sheet, $i + 2, $row);
        }
        if ($format === self::FORMAT_XLSX) {
            $sheet->getStyle('A2:A' . (count($charts[0]['keys']) + 1))->getNumberFormat()
                ->setFormatCode($times ? 'yyyy-mm-dd hh:mm' : 'yyyy-mm-dd');
            $this->autoSize($sheet, count($header));
            $sheet->freezePane('B2');
        }
    }

    private function tableSheet(Spreadsheet $spreadsheet, string $title, array $table): void
    {
        $sheet = $this->addSheet($spreadsheet, $title);
        $header = $table['columns'];
        foreach ($table['formats'] as $i => $format) {
            if ($format === 'bytes') {
                $header[$i] .= ' (' . Yii::t('CommunityInsightsModule.base', 'bytes') . ')';
            }
        }
        // The note of the table, when there is one, is a row above the
        // header: a sheet has no other place for it.
        $first = 1;
        $note = implode(' ', array_filter([$table['waiting'] ?? null, $table['note'] ?? null]));
        if ($note !== '') {
            $this->writeRow($sheet, 1, [$note]);
            $first = 2;
        }
        $this->writeRow($sheet, $first, $header);
        $this->styleHeader($sheet, $first);
        foreach ($table['rows'] as $i => $row) {
            foreach ($table['formats'] as $c => $format) {
                if ($format === 'date' && $row[$c] !== null) {
                    $row[$c] = Date::stringToExcel($row[$c]);
                    $sheet->getStyle(Coordinate::stringFromColumnIndex($c + 1) . ($first + 1 + $i))->getNumberFormat()->setFormatCode('yyyy-mm-dd');
                }
            }
            $this->writeRow($sheet, $first + 1 + $i, $row);
        }
        if ($table['rows'] === [] && isset($table['empty'])) {
            $this->writeRow($sheet, $first + 1, [$table['empty']]);
        }
        $this->autoSize($sheet, count($header));
    }

    private function heatmapSheet(Spreadsheet $spreadsheet, string $title, array $heatmap): void
    {
        $sheet = $this->addSheet($spreadsheet, $title);
        $this->writeRow($sheet, 1, array_merge([$heatmap['header']], range(0, 23)));
        $this->styleHeader($sheet);
        foreach ($heatmap['rows'] as $i => $hours) {
            $this->writeRow($sheet, $i + 2, array_merge([$heatmap['days'][$i]], $hours));
        }
        $this->autoSize($sheet, 1);
    }

    /**
     * The first sheet of the export of all the tabs: what the file contains,
     * how the figures are recorded and how to read the sheets of data.
     */
    private function guideSheet(Spreadsheet $spreadsheet, Report $report, array $labels): void
    {
        $sheet = $this->addSheet($spreadsheet, Yii::t('CommunityInsightsModule.base', 'Guide'));
        $minutes = $this->module->getSampleInterval();
        $days = $this->module->getSampleRetentionDays();

        $sections = [
            Yii::t('CommunityInsightsModule.base', 'How the figures are recorded') => [
                [Yii::t('CommunityInsightsModule.base', 'Users online'), Yii::t('CommunityInsightsModule.base', 'Counted every {minutes} minutes (a sample). The samples are kept for {days} days and used for the last 24 hours and the weekly pattern; the peak and the average of each day are kept for good.', ['minutes' => $minutes, 'days' => $days])],
                [Yii::t('CommunityInsightsModule.base', 'Active users'), Yii::t('CommunityInsightsModule.base', 'Recorded from the requests of the users at each run of the cron jobs of HumHub (every minute).')],
                [Yii::t('CommunityInsightsModule.base', 'All the other figures'), Yii::t('CommunityInsightsModule.base', 'Recorded once a day, in the night, by the cron jobs of HumHub. The figures of a day are final only after the daily run of the following night.')],
            ],
            Yii::t('CommunityInsightsModule.base', 'The sheets of this file') => [
                [$labels[Report::TAB_OVERVIEW], Yii::t('CommunityInsightsModule.base', 'How the community grows and how it is used, all together: users, active users, users online, content, files and spaces.')],
                [$labels[Report::TAB_ENGAGEMENT], Yii::t('CommunityInsightsModule.base', 'Who writes, not only who reads: the authors per day, week and month, the concentration of the contributions in the top 10 authors, the spaces alive, the members back after an absence, the cohorts by month of registration and when the community writes.')],
                [$labels[Report::TAB_USERS], Yii::t('CommunityInsightsModule.base', 'Registered users and new users, the active users per day, week and month, the stickiness, the users by status, by language and by time zone.')],
                [$labels[Report::TAB_ONLINE], Yii::t('CommunityInsightsModule.base', 'The users online and active now and per day, the devices, browsers and systems when they are recorded, the sheet of the last 24 hours and the sheet of the weekly pattern (the average users online by weekday and hour).')],
                [$labels[Report::TAB_CONTENT], Yii::t('CommunityInsightsModule.base', 'The content and the new content by type, the comments and the likes, how much content gets an answer from other users.')],
                [$labels[Report::TAB_INTERACTIONS], Yii::t('CommunityInsightsModule.base', 'The private messages, the reported content and the friendships, when their modules are enabled.')],
                [$labels[Report::TAB_FILES], Yii::t('CommunityInsightsModule.base', 'The files by type, their number and their sizes, the storage used.')],
                [$labels[Report::TAB_SPACES], Yii::t('CommunityInsightsModule.base', 'The spaces by status and by visibility, the new spaces, the activity of each space and the spaces to follow.')],
            ],
            Yii::t('CommunityInsightsModule.base', 'The columns of the Data sheets') => [
                [Yii::t('CommunityInsightsModule.base', 'Period start'), Yii::t('CommunityInsightsModule.base', 'The first day of the period of the row: a day, a week (from Monday) or a month, depending on the range of the export. Days and hours are those of the platform ({timeZone}).', ['timeZone' => Yii::$app->timeZone])],
                [Yii::t('CommunityInsightsModule.base', 'Totals (Users, Spaces, Content, Files, sizes)'), Yii::t('CommunityInsightsModule.base', 'The value on the last day of the period.')],
                [Yii::t('CommunityInsightsModule.base', 'New users, new content and the like'), Yii::t('CommunityInsightsModule.base', 'The sum of the days of the period. The current day is counted from the next daily run.')],
                [Yii::t('CommunityInsightsModule.base', 'Users online (peak) and (average)'), Yii::t('CommunityInsightsModule.base', 'The highest and the average sample of the period.')],
                [Yii::t('CommunityInsightsModule.base', 'Empty cell'), Yii::t('CommunityInsightsModule.base', 'No value for the period: before the recording started, a day with too few samples, or a window of active users no longer covered. An empty cell is not a zero.')],
                [Yii::t('CommunityInsightsModule.base', 'Rebuilt'), Yii::t('CommunityInsightsModule.base', '1: the row has values rebuilt from the creation dates of HumHub, for the days before the module was installed or the days its daily run missed; what was deleted in the meantime is missing.')],
                [Yii::t('CommunityInsightsModule.base', 'In progress'), Yii::t('CommunityInsightsModule.base', '1: the week or month has not ended; its sums, peaks and averages still grow.')],
            ],
            Yii::t('CommunityInsightsModule.base', 'Good to know') => [
                [Yii::t('CommunityInsightsModule.base', 'Guests'), Yii::t('CommunityInsightsModule.base', 'Visitors not signed in, search engines and bots included.')],
                [Yii::t('CommunityInsightsModule.base', 'Sizes'), Yii::t('CommunityInsightsModule.base', 'In bytes, as recorded by HumHub.')],
                [Yii::t('CommunityInsightsModule.base', 'Privacy'), Yii::t('CommunityInsightsModule.base', 'Only aggregated figures; no data of single users.')],
                [Yii::t('CommunityInsightsModule.base', 'Notes'), Yii::t('CommunityInsightsModule.base', 'The last sheet has the details of this export: the period, the step of the rows and the meaning of the figures.')],
            ],
        ];

        $row = 1;
        $this->writeRow($sheet, $row, ['Community Insights', Yii::$app->name]);
        $this->writeRow($sheet, $row + 1, [Yii::t('CommunityInsightsModule.base', 'Generated'), Yii::$app->formatter->asDatetime(time(), 'medium')]);
        $row += 3;
        foreach ($sections as $title => $lines) {
            $this->writeRow($sheet, $row, [$title]);
            $sheet->getStyle('A' . $row)->getFont()->setBold(true)->setSize(12);
            $row++;
            foreach ($lines as $line) {
                $this->writeRow($sheet, $row, $line);
                $row++;
            }
            $row++;
        }
        $sheet->getStyle('A1:A' . $row)->getFont()->setBold(true);
        $this->autoSize($sheet, 2);
    }

    private function notesSheet(Spreadsheet $spreadsheet, Report $report, bool $interactions = false, bool $answers = false): void
    {
        $sheet = $this->addSheet($spreadsheet, Yii::t('CommunityInsightsModule.base', 'Notes'));
        $series = $report->series;
        $steps = [
            Series::STEP_DAY => Yii::t('CommunityInsightsModule.base', 'day'),
            Series::STEP_WEEK => Yii::t('CommunityInsightsModule.base', 'week (from Monday)'),
            Series::STEP_MONTH => Yii::t('CommunityInsightsModule.base', 'month'),
        ];
        $lines = [
            ['Community Insights', Yii::$app->name],
            [Yii::t('CommunityInsightsModule.base', 'Generated'), Yii::$app->formatter->asDatetime(time(), 'medium')],
            [Yii::t('CommunityInsightsModule.base', 'Period'), $series->label() . ' (' . $series->from . ' - ' . $series->to . ')'],
            [Yii::t('CommunityInsightsModule.base', 'One row per'), $steps[$series->step]],
            [Yii::t('CommunityInsightsModule.base', 'Totals'), Yii::t('CommunityInsightsModule.base', 'Value on the last day of the period.')],
            [Yii::t('CommunityInsightsModule.base', 'New'), Yii::t('CommunityInsightsModule.base', 'Sum of the days of the period. The current day is counted from the next daily run.')],
            [Yii::t('CommunityInsightsModule.base', 'Recording since'), $series->firstMeasuredDay() === null
                ? Yii::t('CommunityInsightsModule.base', 'nothing recorded yet')
                : Yii::$app->formatter->asDate($series->firstMeasuredDay(), 'medium') . ' — ' . Yii::t('CommunityInsightsModule.base', 'active and online users, returns after an absence and the cohorts exist only from this day on; the other figures are rebuilt also before')],
            [Yii::t('CommunityInsightsModule.base', 'Rebuilt'), Yii::t('CommunityInsightsModule.base', '1: the row has values rebuilt from the creation dates of HumHub, for the days before the module was installed or the days its daily run missed; what was deleted in the meantime is missing.')],
            [Yii::t('CommunityInsightsModule.base', 'In progress'), Yii::t('CommunityInsightsModule.base', '1: the week or month has not ended; its sums, peaks and averages still grow.')],
            [Yii::t('CommunityInsightsModule.base', 'Active users'), Yii::t('CommunityInsightsModule.base', 'Daily: users with a request on the day (per week or month: the average per day). Weekly and monthly: users with a request in the 7 and 30 days up to the last day of the period.')],
            [Yii::t('CommunityInsightsModule.base', 'Guests'), Yii::t('CommunityInsightsModule.base', 'Visitors not signed in, search engines and bots included.')],
            [Yii::t('CommunityInsightsModule.base', 'Time zone'), Yii::t('CommunityInsightsModule.base', 'Days and hours of the platform ({timeZone}).', ['timeZone' => Yii::$app->timeZone])],
            [Yii::t('CommunityInsightsModule.base', 'Sizes'), Yii::t('CommunityInsightsModule.base', 'In bytes, as recorded by HumHub.')],
            [Yii::t('CommunityInsightsModule.base', 'Privacy'), Yii::t('CommunityInsightsModule.base', 'Only aggregated figures; no data of single users.')],
            [Yii::t('CommunityInsightsModule.base', 'Devices'), Yii::t('CommunityInsightsModule.base', 'Signed-in users only, recorded once a day as kind of device, browser and system (no user agent, no IP address); a user with two devices counts in both.')],
        ];
        if ($answers) {
            $lines[] = [Yii::t('CommunityInsightsModule.base', 'Answers to the content'), Report::answersNote()];
        }
        foreach ($series->notes() as $note) {
            $lines[] = [Yii::t('CommunityInsightsModule.base', 'Period'), $note];
        }
        // Why some interactions have no sheet or no column.
        if ($interactions) {
            foreach ((new Interactions($this->module))->alerts() as $alert) {
                $lines[] = [Yii::t('CommunityInsightsModule.base', 'Interactions'), $alert['text']];
            }
        }
        $lines[] = [Yii::t('CommunityInsightsModule.base', 'File types'), Yii::t('CommunityInsightsModule.base', 'Counted from the type stored by HumHub on upload; the extension decides when the stored type is generic. The extensions of each type:')];
        foreach (FileCategory::ALL as $category) {
            $extensions = FileCategory::extensions($category);
            $lines[] = [
                FileCategory::label($category),
                $extensions === [] ? Yii::t('CommunityInsightsModule.base', 'Everything that is none of the types above.') : implode(', ', $extensions),
            ];
        }
        foreach ($lines as $i => $line) {
            $this->writeRow($sheet, $i + 1, $line);
        }
        $sheet->getStyle('A1:A' . count($lines))->getFont()->setBold(true);
        $this->autoSize($sheet, 2);
    }

    private function addSheet(Spreadsheet $spreadsheet, string $title): Worksheet
    {
        // Excel: at most 31 characters, none of \ / ? * [ ] :, unique.
        $base = mb_substr(trim(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $title)), 0, 28);
        $name = $base;
        for ($i = 2; $spreadsheet->sheetNameExists($name); $i++) {
            $name = $base . ' ' . $i;
        }

        return $spreadsheet->addSheet(new Worksheet($spreadsheet, $name));
    }

    /**
     * Bold on a light blue background, to tell the header row from the data.
     */
    private function styleHeader(Worksheet $sheet, int $row = 1): void
    {
        $style = $sheet->getStyle('A' . $row . ':' . $sheet->getHighestColumn($row) . $row);
        $style->getFont()->setBold(true);
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFDDEBF7');
    }

    private function writeRow(Worksheet $sheet, int $row, array $values): void
    {
        foreach (array_values($values) as $i => $value) {
            if ($value === null) {
                continue;
            }
            $cell = Coordinate::stringFromColumnIndex($i + 1) . $row;
            // A string stays a string even when it looks like a number
            // ("+0" of the cohort triangle), a number stays a number.
            if (is_string($value)) {
                $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
            } else {
                $sheet->setCellValue($cell, $value);
            }
        }
    }

    private function autoSize(Worksheet $sheet, int $columns): void
    {
        for ($i = 1; $i <= $columns; $i++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
        }
    }

    /**
     * The runtime directory of the module, or the one of the system when the
     * web server cannot write there (e.g. created by a console command run
     * as another user).
     */
    private function tempDir(): string
    {
        $dir = Yii::getAlias('@runtime/community-insights');
        try {
            FileHelper::createDirectory($dir);
        } catch (\Throwable) {
        }
        if (is_dir($dir) && is_writable($dir)) {
            return $dir;
        }

        return sys_get_temp_dir();
    }

    /**
     * Deletes the exports left behind by a request that ended before
     * sending them (the file is deleted once sent).
     */
    private function deleteStaleFiles(string $dir): void
    {
        foreach (glob($dir . DIRECTORY_SEPARATOR . self::TEMP_PREFIX . '*') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < time() - 3600) {
                @unlink($file);
            }
        }
    }
}
