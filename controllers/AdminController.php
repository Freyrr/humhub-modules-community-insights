<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\controllers;

use humhub\modules\admin\components\Controller;
use humhub\modules\admin\permissions\ManageModules;
use humhub\modules\admin\permissions\SeeAdminInformation;
use humhub\modules\communityInsights\models\ConfigureForm;
use humhub\modules\communityInsights\Module;
use humhub\modules\communityInsights\services\Backfill;
use humhub\modules\communityInsights\services\Exporter;
use humhub\modules\communityInsights\services\Health;
use humhub\modules\communityInsights\services\People;
use humhub\modules\communityInsights\services\Report;
use humhub\modules\communityInsights\services\Series;
use humhub\modules\communityInsights\services\Signals;
use Yii;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * The module page: one tab per area, the settings and the export.
 *
 * The figures are for users who may see the information pages of the
 * administration (permission "See admin information"), so that they can
 * be given to community managers who are not system administrators. The
 * settings need the permission to manage modules too.
 *
 * @property Module $module
 */
class AdminController extends Controller
{
    public const TAB_SETTINGS = 'settings';

    /**
     * Actions that change the module: they need the permission to manage
     * modules too. Checked in beforeAction() and not with an access rule:
     * HumHub lets a request through when any permission rule matches, so a
     * second rule would not restrict anything.
     */
    private const MANAGE_ACTIONS = ['settings', 'rebuild'];

    /**
     * @inheritdoc
     */
    protected function getAccessRules()
    {
        return [
            ['permission' => SeeAdminInformation::class],
        ];
    }

    /**
     * @inheritdoc
     */
    public function beforeAction($action)
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        if (in_array($action->id, self::MANAGE_ACTIONS, true) && !Yii::$app->user->can(ManageModules::class)) {
            throw new ForbiddenHttpException(Yii::t('CommunityInsightsModule.base', 'You are not allowed to change the settings of this module.'));
        }
        (new Health($this->module))->recordWebSession();

        return true;
    }

    /**
     * The parameters are typed: for one sent as an array (?range[]=x) Yii
     * answers "bad request" before the action.
     */
    public function actionIndex(string $tab = Report::TAB_OVERVIEW, string $range = Series::RANGE_30D, string $from = '', string $to = '', string $group = '')
    {
        if ($tab === self::TAB_SETTINGS) {
            return $this->redirect(['settings']);
        }
        $tab = in_array($tab, Report::TABS, true) ? $tab : Report::TAB_OVERVIEW;
        $warnings = (new Health($this->module))->warnings();
        $range = Series::requested($range, $from, $to);
        if (!Series::isValid($range)) {
            $range = Series::RANGE_30D;
            $warnings[] = ['level' => 'info', 'text' => Yii::t('CommunityInsightsModule.base', 'The dates are not valid: the last 30 days are shown.')];
        }

        // The tables of the module may be missing or damaged (a migration
        // failed, a backup partly restored): the page still opens, with a
        // warning instead of the figures.
        $groups = [];
        try {
            if ($tab === Report::TAB_GROUPS) {
                $groups = People::groups();
                if ($group !== '' && !isset($groups[(int)$group])) {
                    $warnings[] = ['level' => 'info', 'text' => Yii::t('CommunityInsightsModule.base', 'This group does not exist or has fewer than {count} members: all the users are shown.', ['count' => People::MIN_GROUP])];
                }
            }
            $group = isset($groups[(int)$group]) ? (int)$group : null;
            $report = new Report($range, $this->module, null, false, $group);
            $data = $report->tab($tab);
            if ($tab === Report::TAB_CONTENT) {
                array_push($data['tables'], ...$report->contentLists());
            }
            $range = $report->series->range;
        } catch (\Throwable $e) {
            Yii::error($e, 'community-insights');
            $data = null;
            $group = null;
            $warnings[] = ['level' => 'warning', 'text' => Yii::t('CommunityInsightsModule.base',
                'The figures cannot be read: the tables of the module are missing or damaged. The error was logged; disabling and enabling the module starts the recording over, but loses the history.')];
        }

        $signals = [];
        if ($tab === Report::TAB_OVERVIEW && $data !== null) {
            try {
                $signals = (new Signals())->compute();
            } catch (\Throwable $e) {
                Yii::error($e, 'community-insights');
            }
        }

        return $this->render('index', [
            'tab' => $tab,
            'range' => $range,
            'data' => $data,
            'warnings' => $warnings,
            'signals' => $signals,
            'groups' => $groups,
            'group' => $group,
            'module' => $this->module,
        ]);
    }

    public function actionSettings()
    {
        $form = new ConfigureForm($this->module);
        if ($form->load(Yii::$app->request->post()) && $form->save()) {
            $this->view->saved();

            return $this->redirect(['settings']);
        }

        return $this->render('index', [
            'tab' => self::TAB_SETTINGS,
            'range' => Series::RANGE_30D,
            'model' => $form,
            'warnings' => (new Health($this->module))->warnings(),
            'module' => $this->module,
        ]);
    }

    /**
     * Requests a new rebuild of the history: the values rebuilt before are
     * replaced, the measured ones are kept. Requested again while one waits
     * or runs, nothing is queued twice (see Backfill::queue()).
     */
    public function actionRebuild()
    {
        if (!Yii::$app->request->isPost) {
            throw new BadRequestHttpException('POST required.');
        }
        $done = Backfill::queue($this->module, true);
        if ($done === Backfill::QUEUE_PENDING) {
            $this->view->info(Yii::t('CommunityInsightsModule.base', 'A rebuild of the history is already waiting in the queue of HumHub: it will read the data as they are when it starts.'));
        } elseif ($done === Backfill::QUEUE_AGAIN) {
            $this->view->info(Yii::t('CommunityInsightsModule.base', 'The history is being rebuilt: it will be rebuilt once more at the end, to include the latest data.'));
        } else {
            $this->view->success(Yii::t('CommunityInsightsModule.base', 'The history will be rebuilt by the queue of HumHub in the next minutes.'));
        }

        return $this->redirect(['settings']);
    }

    public function actionExport(string $tab = Report::TAB_OVERVIEW, string $range = Series::RANGE_30D, string $format = Exporter::FORMAT_CSV, string $group = '')
    {
        if ($tab !== 'all' && !in_array($tab, Report::TABS, true)) {
            throw new BadRequestHttpException('Unknown tab.');
        }
        try {
            $group = $tab === Report::TAB_GROUPS && isset(People::groups()[(int)$group]) ? (int)$group : null;
            $file = (new Exporter($this->module))->export($tab, $range, $format, null, false, $group);
        } catch (\Throwable $e) {
            Yii::error($e, 'community-insights');
            $this->view->error(Yii::t('CommunityInsightsModule.base', 'The export failed. The error was logged.'));

            return $this->redirect(['index', 'tab' => $tab === 'all' ? Report::TAB_OVERVIEW : $tab, 'range' => $range]);
        }
        $response = Yii::$app->response;
        $response->on(Response::EVENT_AFTER_SEND, static function () use ($file) {
            @unlink($file['path']);
        });

        $mimeType = str_ends_with($file['name'], '.csv')
            ? 'text/csv'
            : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

        return $response->sendFile($file['path'], $file['name'], ['mimeType' => $mimeType]);
    }
}
