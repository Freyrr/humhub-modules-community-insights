<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;

/* @var $this View */
/* @var $groups array<int, string> id => name */
/* @var $group int|null the group shown; null: all the users */
/* @var $url callable(int|null): array the address of the page for a group */

$all = Yii::t('CommunityInsightsModule.base', 'All users');
?>
<div class="dropdown">
    <button class="btn btn-sm dropdown-toggle <?= $group === null ? 'btn-light' : 'btn-primary' ?>" type="button" id="community-insights-group"
            data-bs-toggle="dropdown" aria-expanded="false">
        <i class="fa fa-users"></i> <?= Yii::t('CommunityInsightsModule.base', 'Group') ?>: <?= Html::encode($groups[$group ?? 0] ?? $all) ?>
    </button>
    <ul class="dropdown-menu ci-groups" aria-labelledby="community-insights-group">
        <?php foreach ([0 => $all] + $groups as $id => $name): ?>
            <li><?= Html::a(Html::encode($name), $url($id === 0 ? null : $id), [
                'class' => 'dropdown-item' . ($id === ($group ?? 0) ? ' active' : ''),
                'aria-current' => $id === ($group ?? 0) ? 'page' : null,
            ]) ?></li>
        <?php endforeach; ?>
    </ul>
</div>
