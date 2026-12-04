<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\models;

use humhub\components\ActiveRecord;

/**
 * A user who made at least one request on a day. Needed only to count the
 * active users over 7 and 30 days without counting anybody twice; kept for
 * Module::$activeDayRetentionDays days and deleted with the user.
 *
 * @property string $day Y-m-d
 * @property int $user_id
 */
class ActiveDay extends ActiveRecord
{
    /**
     * @inheritdoc
     */
    public static function tableName()
    {
        return 'community_insights_active_day';
    }

    /**
     * @inheritdoc
     */
    public static function primaryKey()
    {
        return ['day', 'user_id'];
    }
}
