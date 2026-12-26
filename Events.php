<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights;

use humhub\helpers\ControllerHelper;
use humhub\modules\admin\permissions\SeeAdminInformation;
use humhub\modules\admin\widgets\AdminMenu;
use humhub\modules\communityInsights\controllers\SpaceController;
use humhub\modules\communityInsights\jobs\SnapshotJob;
use humhub\modules\communityInsights\services\Devices;
use humhub\modules\communityInsights\services\Sampler;
use humhub\modules\communityInsights\services\Snapshot;
use humhub\modules\space\models\Space;
use humhub\modules\space\widgets\HeaderControlsMenu;
use humhub\modules\space\widgets\Menu;
use humhub\modules\ui\menu\MenuLink;
use Throwable;
use Yii;
use yii\base\ActionEvent;
use yii\base\Event;

/**
 * Event handlers.
 *
 * No error of this module may ever break a page or a cron job of HumHub:
 * whatever escapes a handler is logged and HumHub goes on as if the module
 * were not installed.
 */
class Events
{
    public static function onAdminMenuInit(Event $event): void
    {
        try {
            $menu = $event->sender;
            if (!$menu instanceof AdminMenu || self::getModule() === null) {
                return;
            }
            $menu->addEntry(new MenuLink([
                'id' => 'community-insights',
                'label' => Yii::t('CommunityInsightsModule.base', 'Community Insights'),
                'url' => ['/community-insights/admin'],
                'icon' => 'line-chart',
                // Right before "Information" (1000).
                'sortOrder' => 950,
                'isActive' => ControllerHelper::isActivePath('community-insights', 'admin'),
                'isVisible' => Yii::$app->user->can(SeeAdminInformation::class),
            ]));
        } catch (Throwable $e) {
            self::logError($e);
        }
    }

    /**
     * Before every action of the web application: the kind of device of a
     * signed-in user, once per day and browser (see Devices).
     */
    public static function onWebBeforeAction(Event $event): void
    {
        try {
            $module = self::getModule();
            if ($module !== null) {
                (new Devices($module))->recordRequest();
            }
        } catch (Throwable $e) {
            self::logError($e);
        }
    }

    /**
     * "Statistics" in the menu of a space (gear icon), for who may see them.
     */
    public static function onSpaceHeaderControlsInit(Event $event): void
    {
        try {
            $menu = $event->sender;
            if (!$menu instanceof HeaderControlsMenu || !$menu->space instanceof Space || self::getModule() === null
                || !SpaceController::canView($menu->space)) {
                return;
            }
            $menu->addEntry(new MenuLink([
                'id' => 'community-insights-space',
                'label' => Yii::t('CommunityInsightsModule.base', 'Statistics'),
                'url' => $menu->space->createUrl('/community-insights/space/index'),
                'icon' => 'line-chart',
                // After "Modules" (400), before the divider (500).
                'sortOrder' => 450,
                'isActive' => ControllerHelper::isActivePath('community-insights', 'space'),
            ]));
        } catch (Throwable $e) {
            self::logError($e);
        }
    }

    /**
     * "Statistics" in the menu on the left of a space, under the stream, for
     * who may see the information pages of the administration. The owner and
     * the administrators of the space have it under the gear icon.
     */
    public static function onSpaceMenuInit(Event $event): void
    {
        try {
            $menu = $event->sender;
            if (!$menu instanceof Menu || !$menu->space instanceof Space || self::getModule() === null
                || Yii::$app->user->isGuest || !Yii::$app->user->can(SeeAdminInformation::class)
                // HumHub shows no menu there, not even the stream.
                || ($menu->space->visibility == Space::VISIBILITY_NONE && !$menu->space->isMember())) {
                return;
            }
            $menu->addEntry(new MenuLink([
                'id' => 'community-insights-space-menu',
                'label' => Yii::t('CommunityInsightsModule.base', 'Statistics'),
                'url' => $menu->space->createUrl('/community-insights/space/index'),
                'icon' => 'line-chart',
                // Right after the stream (100).
                'sortOrder' => 110,
                'isActive' => ControllerHelper::isActivePath('community-insights', 'space'),
            ]));
        } catch (Throwable $e) {
            self::logError($e);
        }
    }

    /**
     * After every "cron/run" (every minute): takes a sample of the users
     * online when the interval set in the module has passed, and has the day
     * before counted shortly after midnight.
     */
    public static function onCronAfterAction(ActionEvent $event): void
    {
        try {
            $module = self::getModule();
            if ($module !== null && $event->action !== null && $event->action->id === 'run') {
                try {
                    (new Sampler($module))->sampleIfDue();
                } catch (Throwable $e) {
                    // The day before is counted anyway.
                    self::logError($e);
                }
                Snapshot::queueIfDue($module);
            }
        } catch (Throwable $e) {
            self::logError($e);
        }
    }

    public static function onCronDailyRun(Event $event): void
    {
        try {
            if (self::getModule() !== null) {
                Yii::$app->queue->push(new SnapshotJob());
            }
        } catch (Throwable $e) {
            self::logError($e);
        }
    }

    private static function logError(Throwable $e): void
    {
        try {
            Yii::error($e, 'community-insights');
        } catch (Throwable) {
        }
    }

    private static function getModule(): ?Module
    {
        $module = Yii::$app->getModule('community-insights');

        return $module instanceof Module ? $module : null;
    }
}
