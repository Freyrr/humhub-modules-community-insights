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

    public function testTheUpdateCorrectsTheMessagesAlreadyRecorded(): void
    {
        require_once dirname(__DIR__, 3) . '/migrations/m261222_000000_messages.php';
        $db = \Yii::$app->db;
        $store = \humhub\modules\communityInsights\services\DailyStore::class;
        // 1.0.3 counted 2 messages, 2 who joined and 1 who left; on the second
        // day a message was deleted since then; the third had only messages.
        $store::put('2026-02-01', ['messages.new' => ['' => 5], 'messages.senders' => ['' => 3]]);
        $store::put('2026-02-02', ['messages.new' => ['' => 4], 'messages.senders' => ['' => 2]]);
        $store::put('2026-02-03', ['messages.new' => ['' => 7], 'messages.senders' => ['' => 4], 'messages.conversations' => ['' => 1]]);
        $read = static fn() => array_map('intval', (new \yii\db\Query())->select('value')->from('community_insights_daily')
            ->where(['metric' => ['messages.new', 'messages.senders']])->orderBy(['day' => SORT_ASC, 'metric' => SORT_ASC])->column());
        $run = static function (): void {
            ob_start();
            try {
                (new \m261222_000000_messages())->safeUp();
            } finally {
                ob_end_clean();
            }
        };

        // Without the module Mail nothing changes and nothing fails.
        $run();
        $this->assertSame([5, 3, 4, 2, 7, 4], $read());

        $db->createCommand('CREATE TEMPORARY TABLE message_entry (id INT PRIMARY KEY AUTO_INCREMENT, user_id INT, created_at DATETIME, type TINYINT NOT NULL DEFAULT 0)')->execute();
        try {
            $entries = [['01', 1, 0], ['01', 1, 0], ['01', 2, 1], ['01', 3, 1], ['01', 3, 2], ['02', 1, 0], ['02', 1, 0], ['02', 2, 1], ['03', 1, 0]];
            foreach ($entries as [$day, $user, $type]) {
                $db->createCommand()->insert('message_entry', ['user_id' => $user, 'created_at' => "2026-02-$day 10:00:00", 'type' => $type])->execute();
            }
            $run();
            $this->assertSame([2, 1, 3, 1, 7, 4], $read());
        } finally {
            $db->createCommand('DROP TEMPORARY TABLE message_entry')->execute();
            $db->schema->refreshTableSchema('message_entry');
        }
    }

}
