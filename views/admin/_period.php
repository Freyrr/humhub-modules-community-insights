<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\communityInsights\services\Series;

/* @var $this View */
/* @var $range string the period shown */
/* @var $url callable(array): string the address of the page with these parameters */

// The dates chosen, or the last 30 days to start from.
$custom = Series::dates($range);
$today = date('Y-m-d');
[$from, $to] = $custom ?? [date('Y-m-d', strtotime($today . ' -29 days')), $today];
?>
<div class="btn-group btn-group-sm ci-periods" role="group" aria-label="<?= Html::encode(Yii::t('CommunityInsightsModule.base', 'Period')) ?>">
    <?php foreach (Series::rangeLabels() as $one => $label): ?>
        <?= Html::a(Html::encode($label), $url(['range' => $one]), [
            'class' => 'btn ' . ($one === $range ? 'btn-primary' : 'btn-light'),
            'aria-current' => $one === $range ? 'page' : null,
        ]) ?>
    <?php endforeach; ?>
</div>
<div class="dropdown">
    <button class="btn btn-sm dropdown-toggle <?= $custom === null ? 'btn-light' : 'btn-primary' ?>" type="button" id="community-insights-period"
            data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
        <i class="fa fa-calendar"></i> <?= Html::encode($custom === null ? Yii::t('CommunityInsightsModule.base', 'Custom period') : Series::rangeLabel($range)) ?>
    </button>
    <div class="dropdown-menu p-3" aria-labelledby="community-insights-period">
        <?= Html::beginForm($url([]), 'get', ['id' => 'community-insights-period-form']) ?>
            <div class="mb-2">
                <label class="form-label" for="community-insights-from"><?= Yii::t('CommunityInsightsModule.base', 'From') ?></label>
                <?= Html::input('date', 'from', $from, ['id' => 'community-insights-from', 'class' => 'form-control form-control-sm', 'min' => Series::FIRST_DATE, 'max' => $today, 'required' => true]) ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="community-insights-to"><?= Yii::t('CommunityInsightsModule.base', 'To') ?></label>
                <?= Html::input('date', 'to', $to, ['id' => 'community-insights-to', 'class' => 'form-control form-control-sm', 'min' => Series::FIRST_DATE, 'max' => $today, 'required' => true]) ?>
            </div>
            <button type="submit" class="btn btn-primary btn-sm"><?= Yii::t('CommunityInsightsModule.base', 'Show') ?></button>
        <?= Html::endForm() ?>
    </div>
</div>
