<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\communityInsights\assets\InsightsAsset;
use humhub\modules\communityInsights\services\Series;
use humhub\modules\space\models\Space;

/* @var $this View */
/* @var $space Space */
/* @var $range string */
/* @var $data array|null */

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
        <div class="btn-group btn-group-sm ci-periods mb-3" role="group" aria-label="<?= Yii::t('CommunityInsightsModule.base', 'Period') ?>">
            <?php foreach (Series::rangeLabels() as $one => $label): ?>
                <?= Html::a(Html::encode($label), $space->createUrl('/community-insights/space/index', ['range' => $one]), [
                    'class' => 'btn ' . ($one === $range ? 'btn-primary' : 'btn-light'),
                    'aria-current' => $one === $range ? 'page' : null,
                ]) ?>
            <?php endforeach; ?>
        </div>
        <?php if ($data === null): ?>
            <div class="alert alert-warning"><?= Yii::t('CommunityInsightsModule.base', 'The figures cannot be read. The error was logged.') ?></div>
        <?php else: ?>
            <?= $this->render('@community-insights/views/admin/tabs/report', ['data' => $data, 'tab' => 'space', 'signals' => []]) ?>
        <?php endif; ?>
    </div>
</div>
