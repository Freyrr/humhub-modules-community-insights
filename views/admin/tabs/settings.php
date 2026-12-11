<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\communityInsights\models\ConfigureForm;
use humhub\modules\communityInsights\Module;
use humhub\modules\communityInsights\services\Backfill;
use humhub\widgets\form\ActiveForm;

/* @var $this View */
/* @var $model ConfigureForm */
/* @var $module Module */

$unit = static fn(string $unit) => ['inputTemplate' => '<div class="input-group" style="max-width: 14em;">{input}<span class="input-group-text">'
    . Html::encode($unit) . '</span></div>'];
$formatter = Yii::$app->formatter;
$time = static fn($value) => (int)$value > 0 ? $formatter->asDatetime((int)$value, 'short') : Yii::t('CommunityInsightsModule.base', 'never');
$settings = $module->settings;
$rebuild = Backfill::state($module);
$rebuildBusy = in_array($rebuild['state'], [Backfill::STATE_QUEUED, Backfill::STATE_RUNNING], true);
?>
<?php $form = ActiveForm::begin(['acknowledge' => true, 'id' => 'community-insights-settings']) ?>
<?= $form->field($model, 'sampleInterval')->dropDownList(ConfigureForm::sampleIntervalOptions(), ['style' => 'max-width: 14em;']) ?>
<?= $form->field($model, 'activeMinutes', $unit(Yii::t('CommunityInsightsModule.base', 'minutes')))->input('number', ['min' => 1, 'max' => 60]) ?>
<?= $form->field($model, 'sampleRetentionDays', $unit(Yii::t('CommunityInsightsModule.base', 'days')))->input('number', [
    'min' => Module::MIN_SAMPLE_RETENTION_DAYS,
    'max' => Module::MAX_SAMPLE_RETENTION_DAYS,
]) ?>
<?= $form->field($model, 'csvDelimiter')->dropDownList(ConfigureForm::csvDelimiterOptions(), ['style' => 'max-width: 14em;']) ?>
<?= $form->field($model, 'recordDevices')->checkbox() ?>
<?= Html::saveButton() ?>
<?php ActiveForm::end() ?>

<h4 class="mt-4"><?= Yii::t('CommunityInsightsModule.base', 'Status') ?></h4>
<table class="table table-sm" id="community-insights-status" style="max-width: 48em;">
    <tbody>
    <tr>
        <th scope="row"><?= Yii::t('CommunityInsightsModule.base', 'Recording since') ?></th>
        <td><?= $formatter->asDate($module->getFirstDay(), 'medium') ?></td>
    </tr>
    <tr>
        <th scope="row"><?= Yii::t('CommunityInsightsModule.base', 'Last sample of the users online') ?></th>
        <td><?= $time($settings->getUncached('lastSampleAt')) ?></td>
    </tr>
    <tr>
        <th scope="row"><?= Yii::t('CommunityInsightsModule.base', 'Last daily run') ?></th>
        <td><?= $time($settings->getUncached('lastSnapshotAt')) ?></td>
    </tr>
    <tr>
        <th scope="row"><?= Yii::t('CommunityInsightsModule.base', 'History rebuilt') ?></th>
        <td><?= $time($settings->getUncached('backfillAt')) ?></td>
    </tr>
    <?php if ($rebuild['state'] !== Backfill::STATE_IDLE): ?>
    <tr>
        <th scope="row"><?= Yii::t('CommunityInsightsModule.base', 'Rebuild of the history') ?></th>
        <td id="community-insights-rebuild-state"><?= match ($rebuild['state']) {
            Backfill::STATE_QUEUED => Yii::t('CommunityInsightsModule.base', 'waiting in the queue since {date}', ['date' => $time($rebuild['since'])]),
            Backfill::STATE_RUNNING => Yii::t('CommunityInsightsModule.base', 'running since {date}', ['date' => $time($rebuild['since'])]),
            default => Yii::t('CommunityInsightsModule.base', 'failed on {date}: the error was logged', ['date' => $time($rebuild['since'])]),
        } ?></td>
    </tr>
    <?php endif ?>
    <tr>
        <th scope="row"><?= Yii::t('CommunityInsightsModule.base', 'Session timeout of HumHub') ?></th>
        <td><?= Yii::t('CommunityInsightsModule.base', '{minutes} minutes', ['minutes' => (int)round($module->getSessionTimeout() / 60)]) ?></td>
    </tr>
    </tbody>
</table>

<h4 class="mt-4"><?= Yii::t('CommunityInsightsModule.base', 'History') ?></h4>
<p class="text-body-secondary">
    <?= Yii::t('CommunityInsightsModule.base', 'On installation the module rebuilds the history from the creation dates kept by HumHub, for the days before it was installed and the days without measured values. Rebuild it again after importing data; the values measured by the module are kept.') ?>
</p>
<p class="text-body-secondary">
    <?= Yii::t('CommunityInsightsModule.base', 'Disabling the module deletes the history it recorded, like every HumHub module: export it first (Export, all tabs, since the start).') ?>
</p>
<?= Html::beginForm(['rebuild'], 'post') ?>
<?= Html::submitButton($rebuildBusy
    ? Yii::t('CommunityInsightsModule.base', 'Rebuild in progress...')
    : Yii::t('CommunityInsightsModule.base', 'Rebuild the history'), [
    'class' => 'btn btn-light',
    'id' => 'community-insights-rebuild',
    'disabled' => $rebuildBusy,
    // One request per click: the page reloads after it.
    'data-ui-loader' => '',
]) ?>
<?= Html::endForm() ?>
