<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\models;

use humhub\components\ActiveRecord;

/**
 * The kind of device, browser and system a user signed in with on a day
 * (categories of services\Devices, never the user agent). Kept for
 * Module::$deviceDayRetentionDays days and deleted with the user.
 *
 * @property string $day Y-m-d
 * @property int $user_id
 * @property string $device
 * @property string $access
 * @property string $browser
 * @property string $os
 */
class DeviceDay extends ActiveRecord
{
    /**
     * @inheritdoc
     */
    public static function tableName()
    {
        return 'community_insights_device_day';
    }

    /**
     * @inheritdoc
     */
    public static function primaryKey()
    {
        return ['day', 'user_id', 'device', 'access', 'browser', 'os'];
    }
}
