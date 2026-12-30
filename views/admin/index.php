<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\admin\permissions\ManageModules;
use humhub\modules\communityInsights\assets\InsightsAsset;
use humhub\modules\communityInsights\controllers\AdminController;
use humhub\modules\communityInsights\models\ConfigureForm;
use humhub\modules\communityInsights\Module;
use humhub\modules\communityInsights\services\Exporter;
use humhub\modules\communityInsights\services\Report;
use yii\helpers\Url;

/* @var $this View */
/* @var $tab string */
/* @var $range string */
/* @var $data array|null */
/* @var $model ConfigureForm|null */
/* @var $warnings array<int, array{level: string, text: string}> */
/* @var $signals array<int, array{level: string, text: string}> */
/* @var $module Module */
/* @var $groups array<int, string>|null id => name, in the tab "Groups" */
/* @var $group int|null */

InsightsAsset::register($this);
$this->pageTitle = Yii::t('CommunityInsightsModule.base', 'Community Insights');

$tabs = Report::tabLabels();
if (Yii::$app->user->can(ManageModules::class)) {
    $tabs[AdminController::TAB_SETTINGS] = Yii::t('CommunityInsightsModule.base', 'Settings');
}
// The group chosen in the tab "Groups", kept by its links.
$chosen = isset($group) ? ['group' => $group] : [];
$tabUrl = static fn(string $one) => $one === AdminController::TAB_SETTINGS
    ? ['settings']
    : ['index', 'tab' => $one, 'range' => $range];
?>
<div class="panel panel-default ci-root">
    <div class="panel-heading">
        <?= Yii::t('CommunityInsightsModule.base', '<strong>Community</strong> Insights') ?>
    </div>
    <div class="panel-body">
        <p class="text-body-secondary">
            <?= Yii::t('CommunityInsightsModule.base', 'How the community grows and how it is used. The figures are recorded every day by the module; the users online every {minutes} minutes. The figures are aggregated and nobody is listed by name; the Content tab also lists single posts, only the ones you can open.', [
                'minutes' => $module->getSampleInterval(),
            ]) ?>
        </p>

        <?php foreach ($warnings as $warning): ?>
            <div class="alert alert-<?= $warning['level'] === 'info' ? 'info' : 'warning' ?>"><?= Html::encode($warning['text']) ?></div>
        <?php endforeach; ?>

        <ul class="nav nav-tabs mb-3">
            <?php foreach ($tabs as $one => $label): ?>
                <li class="nav-item">
                    <?= Html::a(Html::encode($label), $tabUrl($one), [
                        'class' => 'nav-link' . ($one === $tab ? ' active' : ''),
                        'aria-current' => $one === $tab ? 'page' : null,
                        'id' => 'community-insights-tab-' . $one,
                    ]) ?>
                </li>
            <?php endforeach; ?>
        </ul>

        <?php if ($tab === AdminController::TAB_SETTINGS): ?>
            <?= $this->render('tabs/settings', ['model' => $model, 'module' => $module]) ?>
        <?php else: ?>
            <div class="ci-toolbar d-flex flex-wrap align-items-center gap-2 mb-3">
                <?= $this->render('_period', ['range' => $range, 'url' => static fn(array $params) => Url::to(['index', 'tab' => $tab] + $chosen + $params)]) ?>
                <?php if ($tab === Report::TAB_GROUPS && $groups !== []): ?>
                    <?= $this->render('_group', ['groups' => $groups, 'group' => $group, 'url' => static fn(?int $id) => ['index', 'tab' => $tab, 'range' => $range] + ($id === null ? [] : ['group' => $id])]) ?>
                <?php endif; ?>
                <div class="dropdown ms-auto">
                    <button class="btn btn-light btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" id="community-insights-export">
                        <i class="fa fa-download"></i> <?= Yii::t('CommunityInsightsModule.base', 'Export') ?>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="community-insights-export">
                        <li><?= Html::a(Yii::t('CommunityInsightsModule.base', 'This tab as CSV'), ['export', 'tab' => $tab, 'range' => $range, 'format' => Exporter::FORMAT_CSV] + $chosen, ['class' => 'dropdown-item', 'data-pjax' => '0']) ?></li>
                        <li><?= Html::a(Yii::t('CommunityInsightsModule.base', 'This tab as Excel'), ['export', 'tab' => $tab, 'range' => $range, 'format' => Exporter::FORMAT_XLSX] + $chosen, ['class' => 'dropdown-item', 'data-pjax' => '0']) ?></li>
                        <li><hr class="dropdown-divider"></li>
                        <li><?= Html::a(Yii::t('CommunityInsightsModule.base', 'All tabs as Excel'), ['export', 'tab' => 'all', 'range' => $range, 'format' => Exporter::FORMAT_XLSX], ['class' => 'dropdown-item', 'data-pjax' => '0']) ?></li>
                    </ul>
                </div>
            </div>
            <?php if ($data !== null): ?>
                <?= $this->render('tabs/report', ['data' => $data, 'tab' => $tab, 'signals' => $signals ?? []]) ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
