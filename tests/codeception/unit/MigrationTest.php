<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use Yii;

/**
 * The tables of the module follow the rules of HumHub for new tables.
 */
class MigrationTest extends InsightsTestCase
{
    private const TABLES = ['community_insights_sample', 'community_insights_daily', 'community_insights_active_day', 'community_insights_device_day'];

    public function testTablesHaveTheCollationOfTheUserTable(): void
    {
        $userCollation = $this->collation('user');
        $this->assertNotNull($userCollation);
        foreach (self::TABLES as $table) {
            $this->assertSame($userCollation, $this->collation($table), "Collation of $table");
        }
    }

    /**
     * tests/bin/run-humhub-tests.sh gives the database another default
     * collation before the module is enabled: the tables took the one of
     * the "user" table, not the default of the database.
     */
    public function testTheCollationDoesNotComeFromTheDatabaseDefault(): void
    {
        $default = Yii::$app->db->createCommand('SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()')->queryScalar();
        if ($default === $this->collation('user')) {
            $this->markTestSkipped('The database has the collation of the "user" table: run the tests with tests/bin/run-humhub-tests.sh.');
        }
        $this->assertNotSame($default, $this->collation('community_insights_daily'));
    }

    public function testTablesUseInnoDbAndKeys(): void
    {
        foreach (self::TABLES as $table) {
            $engine = Yii::$app->db->createCommand('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t', [':t' => $table])->queryScalar();
            $this->assertSame('InnoDB', $engine, $table);
        }
        $this->assertSame(['day', 'metric', 'dimension'], Yii::$app->db->getTableSchema('community_insights_daily', true)->primaryKey);
        $this->assertSame(['day', 'user_id'], Yii::$app->db->getTableSchema('community_insights_active_day', true)->primaryKey);
        $foreignKeys = Yii::$app->db->getTableSchema('community_insights_active_day', true)->foreignKeys;
        $this->assertArrayHasKey('fk_community_insights_active_day_user', $foreignKeys);
        $this->assertSame('user', $foreignKeys['fk_community_insights_active_day_user'][0]);
        $this->assertSame(['day', 'user_id', 'device', 'access', 'browser', 'os'], Yii::$app->db->getTableSchema('community_insights_device_day', true)->primaryKey);
        $this->assertArrayHasKey('fk_community_insights_device_day_user', Yii::$app->db->getTableSchema('community_insights_device_day', true)->foreignKeys);
    }

    private function collation(string $table): ?string
    {
        $value = Yii::$app->db->createCommand('SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t',
            [':t' => Yii::$app->db->schema->getRawTableName($table)])->queryScalar();

        return $value === false ? null : $value;
    }
}
