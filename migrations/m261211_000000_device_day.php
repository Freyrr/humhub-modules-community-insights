<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\Migration;

/**
 * community_insights_device_day: the kinds of device, access (browser or
 * HumHub app), browser and system a user signed in with on a day (categories only: no user agent, no IP).
 * Needed only to count each user once per day and over 30 days; kept for
 * Module::$deviceDayRetentionDays days and deleted with the user. Only the
 * daily counts are kept longer.
 */
class m261211_000000_device_day extends Migration
{
    public function safeUp()
    {
        $this->safeCreateTable('community_insights_device_day', [
            'day' => $this->date()->notNull(),
            'user_id' => $this->integer()->notNull(),
            'device' => $this->string(16)->notNull(),
            'access' => $this->string(16)->notNull()->defaultValue('browser'),
            'browser' => $this->string(16)->notNull(),
            'os' => $this->string(16)->notNull(),
        ]);
        $this->safeAddPrimaryKey('pk_community_insights_device_day', 'community_insights_device_day', ['day', 'user_id', 'device', 'access', 'browser', 'os']);
        $this->safeCreateIndex('idx_community_insights_device_day_user', 'community_insights_device_day', 'user_id');
        $this->safeAddForeignKey('fk_community_insights_device_day_user', 'community_insights_device_day', 'user_id', 'user', 'id', 'CASCADE', 'CASCADE');
    }

    public function safeDown()
    {
        $this->safeDropTable('community_insights_device_day');
    }
}
