<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\commands\CronController;
use humhub\modules\admin\widgets\AdminMenu;
use humhub\modules\communityInsights\Events;
use humhub\modules\communityInsights\Module;
use humhub\modules\space\widgets\HeaderControlsMenu;
use humhub\modules\space\widgets\Menu;
use yii\base\Controller;

return [
    'id' => 'community-insights',
    'class' => Module::class,
    'namespace' => 'humhub\modules\communityInsights',
    'events' => [
        [
            'class' => AdminMenu::class,
            'event' => AdminMenu::EVENT_INIT,
            'callback' => [Events::class, 'onAdminMenuInit'],
        ],
        [
            // Kind of device of the signed-in users, once per day.
            'class' => \humhub\components\Controller::class,
            'event' => \humhub\components\Controller::EVENT_BEFORE_ACTION,
            'callback' => [Events::class, 'onWebBeforeAction'],
        ],
        [
            'class' => HeaderControlsMenu::class,
            'event' => HeaderControlsMenu::EVENT_INIT,
            'callback' => [Events::class, 'onSpaceHeaderControlsInit'],
        ],
        [
            'class' => Menu::class,
            'event' => Menu::EVENT_INIT,
            'callback' => [Events::class, 'onSpaceMenuInit'],
        ],
        [
            // "cron/run" runs every minute: a sample of the users online is
            // taken when the interval set in the module has passed.
            'class' => CronController::class,
            'event' => Controller::EVENT_AFTER_ACTION,
            'callback' => [Events::class, 'onCronAfterAction'],
        ],
        [
            'class' => CronController::class,
            'event' => CronController::EVENT_ON_DAILY_RUN,
            'callback' => [Events::class, 'onCronDailyRun'],
        ],
    ],
    'consoleControllerMap' => [
        'community-insights' => 'humhub\modules\communityInsights\commands\InsightsController',
    ],
];
