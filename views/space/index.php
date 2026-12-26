<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\communityInsights\assets\InsightsAsset;
use humhub\modules\communityInsights\services\Exporter;
use humhub\modules\space\models\Space;

/* @var $this View */
/* @var $space Space */
/* @var $range string */
/* @var $data array|null */
/* @var $validDates bool */

InsightsAsset::register($this);
?>
<div class="panel panel-default ci-root" id="community-insights-space">
    <div class="panel-heading">
        <?= Yii::t('CommunityInsightsModule.base', '<strong>Statistics</strong> of the space') ?>
    </div>
    <div class="panel-body">
        <p class="text-body-secondary">
            <?= Yii::t('CommunityInsightsModule.base', 'Members, content, comments and likes of this space, read from what exists now: deleted content and the members who left are not counted. Only aggregated figures: nobody is listed by name.') ?>
        </p>
        <div class="ci-toolbar d-flex flex-wrap align-items-center gap-2 mb-3">
            <?= $this->render('@community-insights/views/admin/_period', ['range' => $range, 'url' => static fn(array $params) => $space->createUrl('/community-insights/space/index', $params)]) ?>
            <?php if ($data !== null): ?>
                <div class="dropdown ms-auto">
                    <button class="btn btn-light btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" id="community-insights-export">
                        <i class="fa fa-download"></i> <?= Yii::t('CommunityInsightsModule.base', 'Export') ?>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="community-insights-export">
                        <?php foreach ([Exporter::FORMAT_CSV => 'CSV', Exporter::FORMAT_XLSX => 'Excel'] as $format => $label): ?>
                            <li><?= Html::a($label, $space->createUrl('/community-insights/space/export', ['range' => $range, 'format' => $format]), ['class' => 'dropdown-item', 'data-pjax' => '0']) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
        </div>
        <?php if (!$validDates): ?>
            <div class="alert alert-info"><?= Yii::t('CommunityInsightsModule.base', 'The dates are not valid: the last 30 days are shown.') ?></div>
        <?php endif; ?>
        <?php if ($data === null): ?>
            <div class="alert alert-warning"><?= Yii::t('CommunityInsightsModule.base', 'The figures cannot be read. The error was logged.') ?></div>
        <?php else: ?>
            <?= $this->render('@community-insights/views/admin/tabs/report', ['data' => $data, 'tab' => 'space', 'signals' => []]) ?>
        <?php endif; ?>
    </div>
</div>
