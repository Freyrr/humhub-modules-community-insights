<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\Migration;

/**
 * Drops the tables of the module when it is disabled. The module changes
 * no table of HumHub, so nothing else has to be put back.
 */
class uninstall extends Migration
{
    public function up()
    {
        $this->safeDropTable('community_insights_device_day');
        $this->safeDropTable('community_insights_active_day');
        $this->safeDropTable('community_insights_daily');
        $this->safeDropTable('community_insights_sample');
    }

    public function down()
    {
        echo "uninstall does not support migration down.\n";
        return false;
    }
}
