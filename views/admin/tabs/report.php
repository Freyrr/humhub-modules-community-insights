<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\communityInsights\services\Metrics;
use yii\helpers\Json;

/* @var $this View */
/* @var $tab string */
/* @var $data array{kpis: array, charts: array, tables: array, heatmap?: array, alerts?: array} */
/* @var $signals array<int, array{level: string, text: string}> */

$formatter = Yii::$app->formatter;
$format = static function ($value, string $unit) use ($formatter): string {
    if ($value === null || $value === '') {
        return '–';
    }

    return match ($unit) {
        Metrics::UNIT_BYTES, 'bytes' => $formatter->asShortSize($value, 1),
        'percent' => $formatter->asInteger($value) . ' %',
        'decimal' => $formatter->asDecimal($value, 1),
        // From a day on the minutes say nothing; less than a minute is 1.
        'minutes' => Html::encode($formatter->asDuration(60 * ($value >= 1440 ? (int)round($value / 60) * 60 : max(1, $value)))),
        'text' => Html::encode($value),
        'date' => Html::encode($formatter->asDate($value, 'medium')),
        default => $formatter->asInteger($value),
    };
};
$hasRebuilt = false;
foreach ($data['charts'] as $chart) {
    foreach ($chart['series'] as $series) {
        $hasRebuilt = $hasRebuilt || in_array(true, $series['rebuilt'], true);
    }
}
// Nothing recorded yet: where to look.
$noData = Yii::t('CommunityInsightsModule.base', 'No data yet. The module records the figures with the cron jobs of HumHub: the users online every few minutes, the other figures once a day. A warning at the top of the page tells when the cron jobs do not run.');
?>
<?php if (!empty($signals)): ?>
    <div class="ci-signals mb-4">
        <?php foreach ($signals as $signal): ?>
            <?php $class = ['red' => 'danger', 'yellow' => 'warning', 'green' => 'success'][$signal['level']] ?? 'info'; ?>
            <?php $icon = ['red' => 'fa-circle', 'yellow' => 'fa-adjust', 'green' => 'fa-circle'][$signal['level']] ?? 'fa-info-circle'; ?>
            <div class="alert alert-<?= $class ?> ci-signal py-2 mb-2">
                <i class="fa <?= $icon ?>"></i> <?= Html::encode($signal['text']) ?>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php if (!empty($data['alerts'])): ?>
    <div class="ci-alerts mb-4" id="community-insights-alerts">
        <?php foreach ($data['alerts'] as $alert): ?>
            <div class="alert alert-<?= $alert['level'] === 'warning' ? 'warning' : 'info' ?> py-2 mb-2">
                <i class="fa <?= $alert['level'] === 'warning' ? 'fa-exclamation-triangle' : 'fa-info-circle' ?>"></i> <?= Html::encode($alert['text']) ?>
            </div>
        <?php endforeach; ?>
        <?php if ($data['charts'] === []): ?>
            <p class="text-body-secondary"><?= Yii::t('CommunityInsightsModule.base', 'This tab shows the figures of these modules when they are installed and enabled; the rest of Community Insights works without them.') ?></p>
        <?php endif; ?>
    </div>
<?php endif; ?>
<?php foreach ($data['periodNotes'] ?? [] as $note): ?>
    <p class="text-body-secondary small mb-2"><?= Html::encode($note) ?></p>
<?php endforeach; ?>
<div class="ci-kpis mb-4">
    <?php foreach ($data['kpis'] as $kpi): ?>
        <div class="ci-kpi">
            <div class="ci-kpi-label"><?= Html::encode($kpi['label']) ?></div>
            <div class="ci-kpi-value"><?= $format($kpi['value'], $kpi['unit']) ?></div>
            <?php if ($kpi['hint'] !== null): ?>
                <div class="ci-kpi-hint"><?= Html::encode($kpi['hint']) ?></div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>

<div class="row ci-charts">
    <?php foreach ($data['charts'] as $chart): ?>
        <?php
        $config = [
            'type' => $chart['type'],
            'unit' => $chart['unit'],
            'stacked' => $chart['stacked'],
            'labels' => $chart['labels'],
            'series' => array_map(static fn(array $s) => [
                'label' => $s['label'],
                'values' => $s['values'],
                'rebuilt' => $s['rebuilt'],
            ], $chart['series']),
            'incomplete' => $chart['incomplete'],
        ];
        $empty = array_filter($chart['series'], static fn(array $s) => array_filter($s['values'], 'is_int') !== []) === [];
        ?>
        <div class="col-xl-6 mb-4">
            <figure class="ci-chart-card" id="community-insights-chart-<?= Html::encode($chart['id']) ?>">
                <figcaption class="ci-chart-title"><?= Html::encode($chart['title']) ?></figcaption>
                <?php if ($empty && !empty($chart['waiting'])): ?>
                    <p class="text-body-secondary ci-chart-empty ci-waiting"><?= implode('<br>', array_map([Html::class, 'encode'], $chart['waiting'])) ?></p>
                <?php elseif ($empty): ?>
                    <p class="text-body-secondary ci-chart-empty"><?= isset($chart['empty']) ? Html::encode($chart['empty']) : (empty($chart['ownAxis']) && isset($data['noData']) ? Html::encode($data['noData']) : $noData) ?></p>
                <?php else: ?>
                    <div class="ci-chart" data-ci-label="<?= Html::encode($chart['title']) ?>" data-ci-chart="<?= Html::encode(Json::encode($config)) ?>"></div>
                    <?php foreach ($chart['waiting'] ?? [] as $waiting): ?>
                        <p class="ci-chart-note ci-waiting text-body-secondary small"><?= Html::encode($waiting) ?></p>
                    <?php endforeach; ?>
                    <?php if ($chart['note'] !== null): ?>
                        <p class="ci-chart-note text-body-secondary small"><?= Html::encode($chart['note']) ?></p>
                    <?php endif; ?>
                    <?php if ($chart['incomplete'] >= 0): ?>
                        <p class="ci-chart-note text-body-secondary small"><?= Yii::t('CommunityInsightsModule.base', 'The last period has not ended yet (outlined column, dotted line): its values still grow.') ?></p>
                    <?php endif; ?>
                    <details class="ci-chart-data">
                        <summary><?= Yii::t('CommunityInsightsModule.base', 'Show the data') ?></summary>
                        <div class="table-responsive">
                            <table class="table table-sm">
                                <thead>
                                <tr>
                                    <th scope="col"><?= Yii::t('CommunityInsightsModule.base', 'Period') ?></th>
                                    <?php foreach ($chart['series'] as $series): ?>
                                        <th scope="col" class="text-end"><?= Html::encode($series['label']) ?></th>
                                    <?php endforeach; ?>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach (array_reverse(array_keys($chart['labels'])) as $i): ?>
                                    <tr>
                                        <th scope="row"><?= Html::encode($chart['labels'][$i]) ?><?= $i === $chart['incomplete'] ? ' (' . Yii::t('CommunityInsightsModule.base', 'in progress') . ')' : '' ?></th>
                                        <?php foreach ($chart['series'] as $series): ?>
                                            <td class="text-end"><?= $format($series['values'][$i] ?? null, $chart['unit']) ?><?= ($series['rebuilt'][$i] ?? false) ? ' *' : '' ?></td>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </details>
                <?php endif; ?>
            </figure>
        </div>
    <?php endforeach; ?>
</div>
<?php if (($data['recordingSince'] ?? null) !== null): ?>
    <p class="text-body-secondary small">
        <?= Yii::t('CommunityInsightsModule.base', 'The recording started on {date}: before that day the values marked with * (dashed lines, lighter columns) are rebuilt from the creation dates kept by HumHub, and what was deleted in the meantime is missing. Active and online users, returns after an absence and the cohorts cannot be rebuilt: they only exist from the start of the recording.', ['date' => Yii::$app->formatter->asDate($data['recordingSince'], 'medium')]) ?>
    </p>
<?php elseif ($hasRebuilt): ?>
    <p class="text-body-secondary small">
        <?= Yii::t('CommunityInsightsModule.base', 'Dashed lines, lighter columns and values marked with * are rebuilt from the creation dates kept by HumHub: for the days before the module was installed and for the days its daily run missed. What was deleted in the meantime is missing.') ?>
    </p>
<?php endif; ?>

<?php if (isset($data['heatmap'])): ?>
    <?php $heatmap = $data['heatmap']; ?>
    <h5 class="mt-2"><?= Html::encode($heatmap['title']) ?></h5>
    <p class="text-body-secondary small"><?= Html::encode($heatmap['note']) ?></p>
    <?php if ($heatmap['empty']): ?>
        <p class="text-body-secondary"><?= $noData ?></p>
    <?php else: ?>
        <div class="table-responsive mb-4">
            <table class="ci-heatmap" id="community-insights-heatmap">
                <thead>
                <tr>
                    <th scope="col"></th>
                    <?php for ($h = 0; $h < 24; $h++): ?>
                        <th scope="col"><?= $h ?></th>
                    <?php endfor; ?>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($heatmap['rows'] as $d => $hours): ?>
                    <tr>
                        <th scope="row"><?= Html::encode($heatmap['days'][$d]) ?></th>
                        <?php foreach ($hours as $h => $value): ?>
                            <?php
                            // 9 steps of one hue, from almost the surface to full.
                            $step = $value === null || $heatmap['max'] === 0 ? -1 : (int)round($value / $heatmap['max'] * 8);
                            // No sample at that hour is not 0 users online.
                            $title = $value === null
                                ? Yii::t('CommunityInsightsModule.base', '{day} {hour}:00: no data', ['day' => $heatmap['days'][$d], 'hour' => $h])
                                : strtr($heatmap['tooltip'], [
                                    '{day}' => $heatmap['days'][$d],
                                    '{hour}' => $h,
                                    '{count}' => $value,
                                ]);
                            ?>
                            <td class="ci-heat-<?= $step < 0 ? 'none' : $step ?>" title="<?= Html::encode($title) ?>">
                                <span class="visually-hidden"><?= $value ?? '–' ?></span>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <div class="ci-heat-legend text-body-secondary small mt-1">
                <span><?= Yii::$app->formatter->asInteger(0) ?></span>
                <?php for ($i = 0; $i <= 8; $i++): ?>
                    <span class="ci-heat-<?= $i ?>"></span>
                <?php endfor; ?>
                <span><?= Yii::$app->formatter->asInteger($heatmap['max']) ?></span>
            </div>
        </div>
    <?php endif; ?>
<?php endif; ?>

<?php foreach ($data['tables'] as $table): ?>
    <h5 class="mt-2"><?= Html::encode($table['title']) ?></h5>
    <?php if (!empty($table['note'])): ?>
        <p class="text-body-secondary small"><?= Html::encode($table['note']) ?></p>
    <?php endif; ?>
    <?php if (!empty($table['waiting']) && $table['rows'] !== []): ?>
        <p class="ci-waiting text-body-secondary small"><?= Html::encode($table['waiting']) ?></p>
    <?php endif; ?>
    <div class="table-responsive mb-4">
        <table class="table table-sm" id="community-insights-table-<?= Html::encode($table['id']) ?>">
            <thead>
            <tr>
                <?php foreach ($table['columns'] as $i => $column): ?>
                    <th scope="col"<?= in_array($table['formats'][$i], ['text', 'date'], true) ? '' : ' class="text-end"' ?>><?= Html::encode($column) ?></th>
                <?php endforeach; ?>
            </tr>
            </thead>
            <tbody>
            <?php if ($table['rows'] === []): ?>
                <tr><td colspan="<?= count($table['columns']) ?>" class="text-body-secondary"><?= isset($table['waiting']) || isset($table['empty']) ? Html::encode($table['waiting'] ?? $table['empty']) : $noData ?></td></tr>
            <?php endif; ?>
            <?php foreach ($table['rows'] as $r => $row): ?>
                <tr>
                    <?php foreach ($row as $i => $value): ?>
                        <?php $cell = $format($value, $table['formats'][$i]); ?>
                        <?php if ($i === 0 && isset($table['links'][$r])): ?>
                            <?php $cell = Html::a($cell, $table['links'][$r]); ?>
                        <?php endif; ?>
                        <td<?= in_array($table['formats'][$i], ['text', 'date'], true) ? '' : ' class="text-end"' ?>><?= $cell ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endforeach; ?>
