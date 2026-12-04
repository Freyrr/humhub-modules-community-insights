<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\models;

use humhub\components\ActiveRecord;

/**
 * One sample of the sessions of HumHub, taken every few minutes.
 *
 * @property int $id
 * @property string $sampled_at
 * @property int $sessions sessions not expired, of users and guests
 * @property int $users users with a session not expired ("online")
 * @property int $active_users users with a request in the last minutes
 * @property int $guests sessions not expired without a user
 */
class Sample extends ActiveRecord
{
    /**
     * @inheritdoc
     */
    public static function tableName()
    {
        return 'community_insights_sample';
    }
}
