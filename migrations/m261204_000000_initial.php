<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\Migration;

/**
 * Creates the tables of the module.
 *
 * The tables are created without explicit options: HumHub 1.19 creates them
 * with the collation (and so the character set) of the "user" table
 * (Migration::createTable()), so that string columns can be compared and
 * joined with the tables of HumHub without "Illegal mix of collations"
 * errors. tests/codeception/unit/MigrationTest checks it.
 *
 * - community_insights_sample: one row per sample of the users online
 *   (every few minutes), kept for a configurable number of days.
 * - community_insights_daily: one value per day, metric and dimension
 *   (for example files.size / image), kept for good. A new metric needs no
 *   new column.
 * - community_insights_active_day: the users active on a day, kept only
 *   for the days needed by the monthly active users; deleted with the user.
 */
class m261204_000000_initial extends Migration
{
    public function safeUp()
    {
        $this->safeCreateTable('community_insights_sample', [
            'id' => $this->primaryKey(),
            'sampled_at' => $this->dateTime()->notNull(),
            'sessions' => $this->integer()->notNull()->defaultValue(0),
            'users' => $this->integer()->notNull()->defaultValue(0),
            'active_users' => $this->integer()->notNull()->defaultValue(0),
            'guests' => $this->integer()->notNull()->defaultValue(0),
        ]);
        $this->safeCreateIndex('idx_community_insights_sample_at', 'community_insights_sample', 'sampled_at');

        // The key stays below the 3072 bytes of InnoDB with a 4-byte
        // character set: 3 + 4 * (64 + 190) + 4.
        $this->safeCreateTable('community_insights_daily', [
            'day' => $this->date()->notNull(),
            'metric' => $this->string(64)->notNull(),
            'dimension' => $this->string(190)->notNull()->defaultValue(''),
            'value' => $this->bigInteger()->notNull()->defaultValue(0),
            'source' => $this->tinyInteger()->notNull()->defaultValue(1),
            'updated_at' => $this->dateTime()->notNull(),
        ]);
        $this->safeAddPrimaryKey('pk_community_insights_daily', 'community_insights_daily', ['day', 'metric', 'dimension']);
        $this->safeCreateIndex('idx_community_insights_daily_series', 'community_insights_daily', ['metric', 'dimension', 'day']);

        $this->safeCreateTable('community_insights_active_day', [
            'day' => $this->date()->notNull(),
            'user_id' => $this->integer()->notNull(),
        ]);
        $this->safeAddPrimaryKey('pk_community_insights_active_day', 'community_insights_active_day', ['day', 'user_id']);
        $this->safeCreateIndex('idx_community_insights_active_day_user', 'community_insights_active_day', 'user_id');
        $this->safeAddForeignKey('fk_community_insights_active_day_user', 'community_insights_active_day', 'user_id', 'user', 'id', 'CASCADE', 'CASCADE');
    }

    public function safeDown()
    {
        $this->safeDropTable('community_insights_active_day');
        $this->safeDropTable('community_insights_daily');
        $this->safeDropTable('community_insights_sample');
    }
}
