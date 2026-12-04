<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\models;

use humhub\components\ActiveRecord;

/**
 * The value of a metric on a day, for one dimension (for example the size
 * of the image files). The metrics are listed in services\Metrics.
 *
 * @property string $day Y-m-d
 * @property string $metric
 * @property string $dimension empty when the metric has no dimension
 * @property int $value
 * @property int $source one of the SOURCE_* constants
 * @property string $updated_at
 */
class DailyValue extends ActiveRecord
{
    /** Measured by the module on the day (or right after it). */
    public const SOURCE_MEASURED = 1;

    /**
     * Rebuilt later from the creation dates kept by HumHub: what was
     * deleted in the meantime is missing, so the value can be lower than it
     * was.
     */
    public const SOURCE_REBUILT = 2;

    /**
     * @inheritdoc
     */
    public static function tableName()
    {
        return 'community_insights_daily';
    }

    /**
     * @inheritdoc
     */
    public static function primaryKey()
    {
        return ['day', 'metric', 'dimension'];
    }
}
