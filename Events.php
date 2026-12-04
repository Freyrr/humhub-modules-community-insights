<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights;

use humhub\helpers\ControllerHelper;
use humhub\modules\admin\permissions\SeeAdminInformation;
use humhub\modules\admin\widgets\AdminMenu;
use humhub\modules\communityInsights\jobs\SnapshotJob;
use humhub\modules\communityInsights\services\Sampler;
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
     * After every "cron/run" (every minute): takes a sample of the users
     * online when the interval set in the module has passed.
     */
    public static function onCronAfterAction(ActionEvent $event): void
    {
        try {
            $module = self::getModule();
            if ($module !== null && $event->action !== null && $event->action->id === 'run') {
                (new Sampler($module))->sampleIfDue();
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
