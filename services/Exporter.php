<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\communityInsights\Module;
use humhub\modules\space\models\Space;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Csv;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Yii;
use yii\helpers\FileHelper;
use yii\helpers\Inflector;
use yii\web\Response;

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
 * In Excel the rebuilt values are orange, with a legend in the notes and in
 * the guide. A CSV file has only the column "Rebuilt".
 *
 * Only aggregated figures are exported, never data of a single user.
 */
class Exporter
{
    /** Name of the files written before they are sent. */
    private const TEMP_PREFIX = 'community-insights-export-';

    public const FORMAT_CSV = 'csv';
    public const FORMAT_XLSX = 'xlsx';

    /** Background and text of the rebuilt values: readable, and orange also in print. */
    private const REBUILT_FILL = 'FFFFE0B2';
    private const REBUILT_TEXT = 'FF8A4500';

    private Module $module;

    /** Time of the export: in the name of the file and in its sheets. */
    private int $generated;

    /** Whether a value of the file is rebuilt, for the legend. */
    private bool $hasRebuilt = false;

    /** @var array<int, array{tab: string, id: string, sheet: string}> the sheets written, for the guide */
    private array $sheets = [];

    public function __construct(?Module $module = null)
    {
        $this->module = $module ?? Yii::$app->getModule('community-insights');
    }

    /**
     * Writes the export to a temporary file.
     *
     * @param string $tab a tab of Report::TABS, or "all" (Excel only)
     * @param bool $allSpaces list the private spaces too (see Report)
     * @param int|null $group the tab "Groups" for the members of this group
     * @return array{path: string, name: string} the file and the name to give it
     */
    public function export(string $tab, string $range, string $format, ?int $now = null, bool $allSpaces = false, ?int $group = null): array
    {
        $format = $format === self::FORMAT_XLSX || $tab === 'all' ? self::FORMAT_XLSX : self::FORMAT_CSV;
        $report = new Report($range, $this->module, $now, $allSpaces, $group);
        $groupName = $group === null ? null : People::groups()[$group] ?? null;
        $tabs = $tab === 'all' ? Report::TABS : [in_array($tab, Report::TABS, true) ? $tab : Report::TAB_OVERVIEW];

        $spreadsheet = self::newSpreadsheet();
        $labels = Report::tabLabels();
        if ($format === self::FORMAT_XLSX && count($tabs) > 1) {
            // The first sheet, written at the end: it lists the others.
            $guide = $this->addSheet($spreadsheet, Yii::t('CommunityInsightsModule.base', 'Guide'));
        }
        $this->sheets = [];
        $this->generated = $now ?? time();
        $this->hasRebuilt = false;
        foreach ($tabs as $one) {
            $data = $report->tab($one);
            $prefix = count($tabs) > 1 ? $labels[$one] . ' - ' : '';
            $this->listSheet($one, ExportGuide::DATA, $this->dataSheet($spreadsheet, $prefix . Yii::t('CommunityInsightsModule.base', 'Data'), $data['charts'], $format));
            if ($data['charts'] === [] && !empty($data['alerts'])) {
                // Nothing to export (modules not installed): the reasons instead.
                $sheet = $this->addSheet($spreadsheet, $prefix . Yii::t('CommunityInsightsModule.base', 'Data'));
                $this->listSheet($one, ExportGuide::DATA, $sheet);
                foreach ($data['alerts'] as $i => $alert) {
                    $this->writeRow($sheet, $i + 1, [$alert['text']]);
                }
            }
            if ($format === self::FORMAT_XLSX) {
                foreach ($data['tables'] as $table) {
                    $this->listSheet($one, $table['id'], $this->tableSheet($spreadsheet, $prefix . $table['title'], $table));
                }
                foreach ($data['charts'] as $chart) {
                    if ($chart['ownAxis']) {
                        $this->listSheet($one, $chart['id'], $this->dataSheet($spreadsheet, $prefix . $chart['title'], [array_merge($chart, ['ownAxis' => false])], $format, true));
                    }
                }
                if (isset($data['heatmap'])) {
                    $this->listSheet($one, 'heatmap-' . $one, $this->heatmapSheet($spreadsheet, $prefix . $data['heatmap']['sheet'], $data['heatmap']));
                }
            }
        }
        if ($format === self::FORMAT_XLSX) {
            $notes = $this->notesSheet($spreadsheet, $report->series, isset($guide), in_array(Report::TAB_INTERACTIONS, $tabs, true), in_array(Report::TAB_CONTENT, $tabs, true), $groupName);
            if (isset($guide)) {
                $this->listSheet('', ExportGuide::NOTES, $notes);
                $this->writeGuide($guide, $labels);
            }
        }

        return [
            'path' => $this->write($spreadsheet, $format),
            'name' => $this->fileName($tab === 'all' ? 'all' : $tabs[0], $group, $report->series->range, $format),
        ];
    }

    /**
     * The statistics of one space: the figures of its page, with the ones of
     * the period before, and the data of its charts. Read at the moment from
     * the tables of HumHub, so nothing in it is rebuilt.
     *
     * @return array{path: string, name: string} the file and the name to give it
     */
    public function exportSpace(Space $space, string $range, string $format, ?int $now = null): array
    {
        $format = $format === self::FORMAT_XLSX ? self::FORMAT_XLSX : self::FORMAT_CSV;
        $series = new Series($range, $now);
        $data = (new SpaceStats($series))->report($space);
        $this->generated = $now ?? time();
        $this->hasRebuilt = false;

        $spreadsheet = self::newSpreadsheet();
        if ($format === self::FORMAT_XLSX) {
            $this->tableSheet($spreadsheet, Yii::t('CommunityInsightsModule.base', 'Summary'), [
                'columns' => [Yii::t('CommunityInsightsModule.base', 'Figure'), Yii::t('CommunityInsightsModule.base', 'Number'), Yii::t('CommunityInsightsModule.base', 'Previous period')],
                'formats' => ['text', 'count', 'count'],
                'rows' => array_map(static fn(array $kpi) => [$kpi['label'], $kpi['value'], $kpi['previous']], $data['kpis']),
            ]);
        }
        $this->dataSheet($spreadsheet, Yii::t('CommunityInsightsModule.base', 'Data'), $data['charts'], $format, false, true);
        if ($format === self::FORMAT_XLSX) {
            $this->spaceNotesSheet($spreadsheet, $space, $series, $data['charts']);
        }

        // Letters and digits only: the name of a space can have any sign.
        $name = trim(substr((string)preg_replace('/[^a-z0-9]+/', '-', strtolower(Inflector::slug((string)$space->name))), 0, 40), '-');

        return [
            'path' => $this->write($spreadsheet, $format),
            'name' => $this->fileName('space-' . ($name === '' ? $space->id : $name), null, $series->range, $format),
        ];
    }

    /**
     * Sends an export to the browser, and deletes it once sent.
     *
     * @param array{path: string, name: string} $file
     */
    public static function send(array $file): Response
    {
        $response = Yii::$app->response;
        $response->on(Response::EVENT_AFTER_SEND, static function () use ($file) {
            @unlink($file['path']);
        });

        return $response->sendFile($file['path'], $file['name'], ['mimeType' => str_ends_with($file['name'], '.csv')
            ? 'text/csv'
            : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    private static function newSpreadsheet(): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->removeSheetByIndex(0);
        $spreadsheet->getProperties()
            ->setCreator('HumHub Community Insights')
            ->setTitle('Community Insights');

        return $spreadsheet;
    }

    /**
     * @return string the path of the file written
     */
    private function write(Spreadsheet $spreadsheet, string $format): string
    {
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

        return $path;
    }

    /**
     * What the file contains and when it was made, to the second, so that
     * two exports of a day never have the same name. All the tabs since the
     * start are one "all".
     */
    private function fileName(string $tab, ?int $group, string $range, string $format): string
    {
        $parts = ['community-insights', $tab];
        if ($group !== null) {
            $parts[] = $group;
        }
        if ($tab !== 'all' || $range !== Series::RANGE_ALL) {
            $parts[] = $range;
        }
        // No colons: Windows does not accept them in a name.
        $parts[] = date('Y-m-d_H-i-s', $this->generated);

        return implode('-', $parts) . '.' . $format;
    }

    /**
     * In the time zone of the platform, as every date of the file and its name.
     */
    private function platformTime(int $time): string
    {
        $formatter = clone Yii::$app->formatter;
        $formatter->timeZone = Yii::$app->timeZone;

        return $formatter->asDatetime($time, 'medium');
    }

    /**
     * Colors the rebuilt values of a column, in ranges: a cell at a time
     * would be slow with years of days.
     *
     * @param array<int, bool> $rebuilt by row of the data, the first is 0
     * @param array<int, mixed> $values
     */
    private function markRebuilt(Worksheet $sheet, int $column, int $firstRow, array $rebuilt, array $values): void
    {
        $letter = Coordinate::stringFromColumnIndex($column);
        $start = null;
        for ($i = 0; $i <= count($values); $i++) {
            $marked = ($rebuilt[$i] ?? false) && ($values[$i] ?? null) !== null;
            if ($marked) {
                $start ??= $i;
            } elseif ($start !== null) {
                $this->styleRebuilt($sheet, $letter . ($firstRow + $start) . ':' . $letter . ($firstRow + $i - 1));
                $this->hasRebuilt = true;
                $start = null;
            }
        }
    }

    private function styleRebuilt(Worksheet $sheet, string $range): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['color' => ['argb' => self::REBUILT_TEXT]],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => self::REBUILT_FILL]],
        ]);
    }

    /**
     * What the colors mean. The first line is the orange one.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private function legend(): array
    {
        return [
            [Yii::t('CommunityInsightsModule.base', 'Orange background'), Yii::t('CommunityInsightsModule.base', 'Rebuilt value: not recorded on the day but computed later, wholly or in part, from the creation dates kept by HumHub, for the days before the module was installed or the days its daily run missed. What was deleted in the meantime is missing, and a new rebuild of the history can change it.')],
            [Yii::t('CommunityInsightsModule.base', 'No background'), Yii::t('CommunityInsightsModule.base', 'Value recorded by the module, which a rebuild of the history never changes, or read from HumHub at the moment of the export.')],
            [Yii::t('CommunityInsightsModule.base', 'In this file'), $this->hasRebuilt
                ? Yii::t('CommunityInsightsModule.base', 'There are rebuilt values.')
                : Yii::t('CommunityInsightsModule.base', 'There are no rebuilt values.')],
        ];
    }

    /**
     * One row per period, one column per series of the charts (charts with
     * their own axis, like the last 24 hours, are left out unless they are
     * the only chart).
     *
     * @param bool $live read from the tables of HumHub: no column "Rebuilt"
     */
    private function dataSheet(Spreadsheet $spreadsheet, string $title, array $charts, string $format, bool $times = false, bool $live = false): ?Worksheet
    {
        $charts = array_values(array_filter($charts, static fn(array $chart) => !$chart['ownAxis']));
        if ($charts === []) {
            return null;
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
        if (!$live) {
            $header[] = Yii::t('CommunityInsightsModule.base', 'Rebuilt (1: from the creation dates kept by HumHub)');
        }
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
            if (!$live) {
                $row[] = $rebuilt ? 1 : 0;
            }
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
            foreach ($columns as $c => $series) {
                $this->markRebuilt($sheet, $c + 2, 2, $series['rebuilt'], $series['values']);
            }
            $this->autoSize($sheet, count($header));
            $sheet->freezePane('B2');
        }

        return $sheet;
    }

    private function tableSheet(Spreadsheet $spreadsheet, string $title, array $table): Worksheet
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
        foreach (array_keys($table['columns']) as $c) {
            $this->markRebuilt($sheet, $c + 1, $first + 1, array_column($table['rebuilt'] ?? [], $c), array_map(static fn(array $row) => $row[$c] ?? null, $table['rows']));
        }
        if ($table['rows'] === [] && isset($table['empty'])) {
            $this->writeRow($sheet, $first + 1, [$table['empty']]);
        }
        $this->autoSize($sheet, count($header));

        return $sheet;
    }

    private function heatmapSheet(Spreadsheet $spreadsheet, string $title, array $heatmap): Worksheet
    {
        $sheet = $this->addSheet($spreadsheet, $title);
        $this->writeRow($sheet, 1, array_merge([$heatmap['header']], range(0, 23)));
        $this->styleHeader($sheet);
        foreach ($heatmap['rows'] as $i => $hours) {
            $this->writeRow($sheet, $i + 2, array_merge([$heatmap['days'][$i]], $hours));
        }
        $this->autoSize($sheet, 1);

        return $sheet;
    }

    /**
     * Notes the sheet for the guide.
     */
    private function listSheet(string $tab, string $id, ?Worksheet $sheet): void
    {
        if ($sheet !== null) {
            $this->sheets[] = ['tab' => $tab, 'id' => $id, 'sheet' => $sheet->getTitle()];
        }
    }

    /**
     * The first sheet of the export of all the tabs, for who does not know
     * the module: the sheets of the file with a link to each, what the
     * figures mean, how they are recorded and how to read the columns.
     */
    private function writeGuide(Worksheet $sheet, array $labels): void
    {
        $minutes = $this->module->getSampleInterval();
        $days = $this->module->getSampleRetentionDays();

        $this->writeRow($sheet, 1, ['Community Insights', Yii::$app->name]);
        $this->writeRow($sheet, 2, [Yii::t('CommunityInsightsModule.base', 'Generated'), $this->platformTime($this->generated)]);

        $next = $this->guideSection($sheet, 4, Yii::t('CommunityInsightsModule.base', 'Colors of the values'), $this->legend());
        $this->styleRebuilt($sheet, 'A5');
        $row = $this->guideSection($sheet, $next, Yii::t('CommunityInsightsModule.base', 'The sheets of this file'), [
            [Yii::t('CommunityInsightsModule.base', 'Sheet'), Yii::t('CommunityInsightsModule.base', 'What it contains'), Yii::t('CommunityInsightsModule.base', 'Refers to')],
        ], true) - 1;
        $tab = '';
        foreach ($this->sheets as $one) {
            if ($one['tab'] !== $tab && $one['tab'] !== '') {
                $tab = $one['tab'];
                $this->writeRow($sheet, $row, [$labels[$tab], ExportGuide::tab($tab)]);
                $sheet->getStyle("A$row:C$row")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFF2F2F2');
                $sheet->getStyle("A$row")->getFont()->setBold(true);
                $row++;
            }
            $this->writeRow($sheet, $row, [$one['sheet'], ...(ExportGuide::sheet($one['id'], $days) ?? [])]);
            $sheet->getCell("A$row")->getHyperlink()->setUrl("sheet://'" . str_replace("'", "''", $one['sheet']) . "'!A1");
            $sheet->getStyle("A$row")->getFont()->setUnderline(true)->getColor()->setARGB('FF0563C1');
            $row++;
        }

        $row = $this->guideSection($sheet, $row + 1, Yii::t('CommunityInsightsModule.base', 'What the figures mean'), [
            [Yii::t('CommunityInsightsModule.base', 'Figure'), Yii::t('CommunityInsightsModule.base', 'Meaning'), Yii::t('CommunityInsightsModule.base', 'Example')],
            ...ExportGuide::figures($this->module->getActiveMinutes()),
        ], true);
        $row = $this->guideSection($sheet, $row, Yii::t('CommunityInsightsModule.base', 'The columns of the Data sheets'), [
            [Yii::t('CommunityInsightsModule.base', 'Period start'), Yii::t('CommunityInsightsModule.base', 'The first day of the period of the row: a day, a week (from Monday) or a month, depending on the range of the export. Days and hours are those of the platform ({timeZone}).', ['timeZone' => Yii::$app->timeZone])],
            [Yii::t('CommunityInsightsModule.base', 'Totals (Users, Spaces, Content, Files, sizes)'), Yii::t('CommunityInsightsModule.base', 'The value on the last day of the period.')],
            [Yii::t('CommunityInsightsModule.base', 'New users, new content and the like'), Yii::t('CommunityInsightsModule.base', 'The sum of the days of the period. The current day is counted from the next daily run.')],
            [Yii::t('CommunityInsightsModule.base', 'Empty cell'), Yii::t('CommunityInsightsModule.base', 'No value for the period: before the recording started, a day with too few samples, or a window of active users no longer covered. An empty cell is not a zero.')],
            [Yii::t('CommunityInsightsModule.base', 'Rebuilt'), Yii::t('CommunityInsightsModule.base', '1: the row has values rebuilt from the creation dates of HumHub, for the days before the module was installed or the days its daily run missed; what was deleted in the meantime is missing.')],
            [Yii::t('CommunityInsightsModule.base', 'In progress'), Yii::t('CommunityInsightsModule.base', '1: the week or month has not ended; its sums, peaks and averages still grow.')],
        ]);
        $row = $this->guideSection($sheet, $row, Yii::t('CommunityInsightsModule.base', 'How the figures are recorded'), [
            [Yii::t('CommunityInsightsModule.base', 'Users online'), Yii::t('CommunityInsightsModule.base', 'Counted every {minutes} minutes (a sample). The samples are kept for {days} days and used for the last 24 hours and the weekly pattern; the peak and the average of each day are kept for good.', ['minutes' => $minutes, 'days' => $days])],
            [Yii::t('CommunityInsightsModule.base', 'Active users'), Yii::t('CommunityInsightsModule.base', 'Recorded from the requests of the users at each run of the cron jobs of HumHub (every minute).')],
            [Yii::t('CommunityInsightsModule.base', 'All the other figures'), Yii::t('CommunityInsightsModule.base', 'Recorded once a day by the cron jobs of HumHub. The figures of a day are final only after the daily run of the following day.')],
        ]);
        $this->guideSection($sheet, $row, Yii::t('CommunityInsightsModule.base', 'Good to know'), [
            [Yii::t('CommunityInsightsModule.base', 'Devices'), Yii::t('CommunityInsightsModule.base', 'Signed-in users only, recorded once a day as kind of device, browser and system (no user agent, no IP address); a user with two devices counts in both.')],
            [Yii::t('CommunityInsightsModule.base', 'Guests'), Yii::t('CommunityInsightsModule.base', 'Visitors not signed in, search engines and bots included.')],
            [Yii::t('CommunityInsightsModule.base', 'Sizes'), Yii::t('CommunityInsightsModule.base', 'In bytes, as recorded by HumHub.')],
            [Yii::t('CommunityInsightsModule.base', 'Privacy'), Yii::t('CommunityInsightsModule.base', 'Only aggregated figures; no data of single users.')],
        ]);

        // Long texts: wrapped in columns that fit a screen.
        foreach (['A' => 34, 'B' => 95, 'C' => 60] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->getStyle('A1:C' . $sheet->getHighestRow())->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
    }

    /**
     * A title and its rows.
     *
     * @param array<int, string[]> $lines
     * @param bool $header the first line is the header of the columns
     * @return int the row where the next section starts
     */
    private function guideSection(Worksheet $sheet, int $row, string $title, array $lines, bool $header = false): int
    {
        $this->writeRow($sheet, $row, [$title]);
        $sheet->getStyle('A' . $row)->getFont()->setBold(true)->setSize(12);
        foreach ($lines as $i => $line) {
            $row++;
            $this->writeRow($sheet, $row, $line);
            if ($header && $i === 0) {
                $this->styleHeader($sheet, $row);
            } else {
                $sheet->getStyle('A' . $row)->getFont()->setBold(true);
            }
        }

        return $row + 2;
    }

    /**
     * The details of the export. What the figures are is left to the guide,
     * when the file has one.
     */
    private function notesSheet(Spreadsheet $spreadsheet, Series $series, bool $guide, bool $interactions = false, bool $answers = false, ?string $group = null): Worksheet
    {
        $sheet = $this->addSheet($spreadsheet, Yii::t('CommunityInsightsModule.base', 'Notes'));
        $lines = [
            ['Community Insights', Yii::$app->name],
            [Yii::t('CommunityInsightsModule.base', 'Generated'), $this->platformTime($this->generated)],
            [Yii::t('CommunityInsightsModule.base', 'Period'), $series->label() . ' (' . $series->from . ' - ' . $series->to . ')'],
            [Yii::t('CommunityInsightsModule.base', 'One row per'), self::steps()[$series->step]],
            [Yii::t('CommunityInsightsModule.base', 'Recording since'), $series->firstMeasuredDay() === null
                ? Yii::t('CommunityInsightsModule.base', 'nothing recorded yet')
                : Yii::$app->formatter->asDate($series->firstMeasuredDay(), 'medium') . ' — ' . Yii::t('CommunityInsightsModule.base', 'active and online users, returns after an absence and the cohorts exist only from this day on; the other figures are rebuilt also before')],
            [Yii::t('CommunityInsightsModule.base', 'Time zone'), Yii::t('CommunityInsightsModule.base', 'Days and hours of the platform ({timeZone}).', ['timeZone' => Yii::$app->timeZone])],
        ];
        if ($group !== null) {
            $lines[] = [Yii::t('CommunityInsightsModule.base', 'Group'), $group];
        }
        // Also in a file with the guide: who looks at the notes finds the colors.
        $legend = count($lines) + 1;
        array_push($lines, ...$this->legend());
        if (!$guide) {
            array_push($lines,
                [Yii::t('CommunityInsightsModule.base', 'Totals'), Yii::t('CommunityInsightsModule.base', 'Value on the last day of the period.')],
                [Yii::t('CommunityInsightsModule.base', 'New'), Yii::t('CommunityInsightsModule.base', 'Sum of the days of the period. The current day is counted from the next daily run.')],
                [Yii::t('CommunityInsightsModule.base', 'Rebuilt'), Yii::t('CommunityInsightsModule.base', '1: the row has values rebuilt from the creation dates of HumHub, for the days before the module was installed or the days its daily run missed; what was deleted in the meantime is missing.')],
                [Yii::t('CommunityInsightsModule.base', 'In progress'), Yii::t('CommunityInsightsModule.base', '1: the week or month has not ended; its sums, peaks and averages still grow.')],
                [Yii::t('CommunityInsightsModule.base', 'Active users'), Yii::t('CommunityInsightsModule.base', 'Daily: users with a request on the day (per week or month: the average per day). Weekly and monthly: users with a request in the 7 and 30 days up to the last day of the period.')],
                [Yii::t('CommunityInsightsModule.base', 'Guests'), Yii::t('CommunityInsightsModule.base', 'Visitors not signed in, search engines and bots included.')],
                [Yii::t('CommunityInsightsModule.base', 'Sizes'), Yii::t('CommunityInsightsModule.base', 'In bytes, as recorded by HumHub.')],
                [Yii::t('CommunityInsightsModule.base', 'Privacy'), Yii::t('CommunityInsightsModule.base', 'Only aggregated figures; no data of single users.')],
                [Yii::t('CommunityInsightsModule.base', 'Devices'), Yii::t('CommunityInsightsModule.base', 'Signed-in users only, recorded once a day as kind of device, browser and system (no user agent, no IP address); a user with two devices counts in both.')],
            );
        }
        if ($answers) {
            $lines[] = [Yii::t('CommunityInsightsModule.base', 'Answers to the content'), Report::answersNote()];
        }
        $rebuiltAt = (int)$this->module->settings->getUncached('backfillAt');
        if ($rebuiltAt > 0) {
            // Two exports of the same period can differ for this.
            $lines[] = [Yii::t('CommunityInsightsModule.base', 'History rebuilt'), $this->platformTime($rebuiltAt)];
        }
        foreach (array_filter([...$series->notes(), $series->pendingNote()]) as $note) {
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
        $this->styleRebuilt($sheet, 'A' . $legend);
        $this->autoSize($sheet, 2);

        return $sheet;
    }

    private function spaceNotesSheet(Spreadsheet $spreadsheet, Space $space, Series $series, array $charts): void
    {
        $sheet = $this->addSheet($spreadsheet, Yii::t('CommunityInsightsModule.base', 'Notes'));
        $lines = [
            ['Community Insights', Yii::$app->name],
            [Yii::t('CommunityInsightsModule.base', 'Generated'), $this->platformTime($this->generated)],
            [Yii::t('CommunityInsightsModule.base', 'Space'), (string)$space->name],
            [Yii::t('CommunityInsightsModule.base', 'Period'), $series->label() . ' (' . $series->from . ' - ' . $series->to . ')'],
            [Yii::t('CommunityInsightsModule.base', 'One row per'), self::steps()[$series->step]],
            [Yii::t('CommunityInsightsModule.base', 'Time zone'), Yii::t('CommunityInsightsModule.base', 'Days and hours of the platform ({timeZone}).', ['timeZone' => Yii::$app->timeZone])],
            [Yii::t('CommunityInsightsModule.base', 'Statistics'), Yii::t('CommunityInsightsModule.base', 'Members, content, comments and likes of this space, read from what exists now: deleted content and the members who left are not counted. Only aggregated figures: nobody is listed by name.')],
            [Yii::t('CommunityInsightsModule.base', 'Previous period'), Yii::t('CommunityInsightsModule.base', 'As many days just before the period, up to yesterday. Empty since the start, or when the space did not exist yet for all of them.')],
            [Yii::t('CommunityInsightsModule.base', 'In progress'), Yii::t('CommunityInsightsModule.base', '1: the week or month has not ended; its sums, peaks and averages still grow.')],
        ];
        foreach ($charts as $chart) {
            if ($chart['note'] !== null) {
                $lines[] = [$chart['title'], $chart['note']];
            }
        }
        foreach ($series->notes() as $note) {
            $lines[] = [Yii::t('CommunityInsightsModule.base', 'Period'), $note];
        }
        foreach ($lines as $i => $line) {
            $this->writeRow($sheet, $i + 1, $line);
        }
        $sheet->getStyle('A1:A' . count($lines))->getFont()->setBold(true);
        $this->autoSize($sheet, 2);
    }

    /**
     * @return array<string, string>
     */
    private static function steps(): array
    {
        return [
            Series::STEP_DAY => Yii::t('CommunityInsightsModule.base', 'day'),
            Series::STEP_WEEK => Yii::t('CommunityInsightsModule.base', 'week (from Monday)'),
            Series::STEP_MONTH => Yii::t('CommunityInsightsModule.base', 'month'),
        ];
    }

    private function addSheet(Spreadsheet $spreadsheet, string $title): Worksheet
    {
        // Excel: at most 31 characters, none of \ / ? * [ ] :, unique.
        $base = trim(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $title));
        $name = trim(mb_substr($base, 0, 31));
        for ($i = 2; $spreadsheet->sheetNameExists($name); $i++) {
            $name = trim(mb_substr($base, 0, 28)) . ' ' . $i;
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
