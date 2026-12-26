<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\controllers;

use humhub\modules\admin\permissions\SeeAdminInformation;
use humhub\modules\communityInsights\permissions\ViewSpaceInsights;
use humhub\modules\communityInsights\services\Exporter;
use humhub\modules\communityInsights\services\Series;
use humhub\modules\communityInsights\services\SpaceStats;
use humhub\modules\content\components\ContentContainerController;
use humhub\modules\space\models\Space;
use Yii;

/**
 * The statistics of one space, in the space: for its owner and
 * administrators (permission ViewSpaceInsights, configurable per space)
 * and for the users who may see the information pages of the
 * administration.
 */
class SpaceController extends ContentContainerController
{
    /**
     * @inheritdoc
     */
    public $validContentContainerClasses = [Space::class];

    public static function canView(Space $space): bool
    {
        if (Yii::$app->user->isGuest) {
            return false;
        }

        return Yii::$app->user->can(SeeAdminInformation::class)
            || $space->getPermissionManager()->can(ViewSpaceInsights::class);
    }

    /**
     * @inheritdoc
     */
    public function beforeAction($action)
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        if (!self::canView($this->contentContainer)) {
            $this->forbidden();
        }

        return true;
    }

    public function actionIndex(string $range = Series::RANGE_30D, string $from = '', string $to = '')
    {
        $range = Series::requested($range, $from, $to);
        $series = new Series($range);
        try {
            $data = (new SpaceStats($series))->report($this->contentContainer);
        } catch (\Throwable $e) {
            Yii::error($e, 'community-insights');
            $data = null;
        }

        return $this->render('index', [
            'space' => $this->contentContainer,
            'range' => $series->range,
            'data' => $data,
            'validDates' => Series::isValid($range),
        ]);
    }

    /**
     * The figures of the page as a file, for who may see the page (see
     * beforeAction()).
     */
    public function actionExport(string $range = Series::RANGE_30D, string $format = Exporter::FORMAT_CSV)
    {
        try {
            $file = (new Exporter())->exportSpace($this->contentContainer, $range, $format);
        } catch (\Throwable $e) {
            Yii::error($e, 'community-insights');
            $this->view->error(Yii::t('CommunityInsightsModule.base', 'The export failed. The error was logged.'));

            return $this->redirect($this->contentContainer->createUrl('/community-insights/space/index', ['range' => $range]));
        }

        return Exporter::send($file);
    }
}
