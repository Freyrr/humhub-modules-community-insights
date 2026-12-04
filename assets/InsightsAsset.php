<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\assets;

use humhub\components\assets\AssetBundle;
use Yii;

/**
 * Charts and styles of the module page. No third-party library: the charts
 * are drawn as SVG by the script of the module.
 */
class InsightsAsset extends AssetBundle
{
    /**
     * @inheritdoc
     */
    public $sourcePath = '@community-insights/resources';

    /**
     * @inheritdoc
     */
    public $js = [
        'js/humhub.communityInsights.charts.js',
    ];

    /**
     * @inheritdoc
     */
    public $css = [
        'css/community-insights.css',
    ];

    /**
     * @inheritdoc
     */
    public static function register($view)
    {
        $view->registerJsConfig('communityInsights.charts', [
            'text' => [
                'total' => Yii::t('CommunityInsightsModule.base', 'Total'),
                'inProgress' => Yii::t('CommunityInsightsModule.base', 'in progress'),
            ],
        ]);

        return parent::register($view);
    }
}
