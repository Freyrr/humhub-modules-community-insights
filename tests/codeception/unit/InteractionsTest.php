<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\communityInsights\services\Collector;
use humhub\modules\communityInsights\services\Exporter;
use humhub\modules\communityInsights\services\Interactions;
use humhub\modules\communityInsights\services\Metrics;
use humhub\modules\communityInsights\services\Report;
use humhub\modules\communityInsights\services\Snapshot;
use Yii;

/**
 * Figures of other modules: never an error, never a zero when the module
 * is not there.
 */
class InteractionsTest extends InsightsTestCase
{
    protected function _after()
    {
        Yii::$app->getModule('friendship')->settings->delete('enable');
        Yii::$app->db->createCommand()->delete('user_friendship')->execute();
        parent::_after();
    }

    public function testModulesNotInstalledAreExplainedAndNothingIsRecorded(): void
    {
        $interactions = new Interactions($this->module());

        // The test platform has neither the mail nor the reportcontent module.
        $this->assertSame(Interactions::STATE_MISSING, $interactions->status()[Interactions::SOURCE_MESSAGES]);
        $this->assertSame(Interactions::STATE_MISSING, $interactions->status()[Interactions::SOURCE_REPORTS]);
        $this->assertSame(Interactions::STATE_DISABLED, $interactions->status()[Interactions::SOURCE_FRIENDSHIPS]);
        $this->assertSame([], $interactions->flows(null, '2026-03-01'));
        $this->assertSame([], $interactions->totals());
        $this->assertCount(3, $interactions->alerts());

        // The daily run, the page and the export go on.
        $this->assertNotNull((new Snapshot($this->module()))->run(strtotime('2026-03-01 12:00')));
        $this->assertArrayNotHasKey(Metrics::REPORTS_OPEN, (new Collector())->totals());
        $data = (new Report('30d', $this->module()))->tab(Report::TAB_INTERACTIONS);
        $this->assertSame([], $data['charts']);
        $this->assertCount(3, $data['alerts']);
        $file = (new Exporter($this->module()))->export('all', '30d', Exporter::FORMAT_XLSX);
        $this->assertFileExists($file['path']);
        @unlink($file['path']);
        $file = (new Exporter($this->module()))->export(Report::TAB_INTERACTIONS, '30d', Exporter::FORMAT_CSV);
        $this->assertFileExists($file['path']);
        @unlink($file['path']);
    }

    public function testFriendshipsAreCountedOnTheDayTheyAreAccepted(): void
    {
        Yii::$app->getModule('friendship')->settings->set('enable', 1);
        $add = static function (int $user, int $friend, string $at): void {
            Yii::$app->db->createCommand()->insert('user_friendship', ['user_id' => $user, 'friend_user_id' => $friend, 'created_at' => $at])->execute();
        };
        $add(1, 2, '2026-02-01 10:00:00');
        $add(2, 1, '2026-02-03 09:00:00');
        // A request not accepted.
        $add(1, 3, '2026-02-02 10:00:00');

        $interactions = new Interactions($this->module());
        $this->assertTrue($interactions->isActive(Interactions::SOURCE_FRIENDSHIPS));
        $this->assertSame(['2026-02-03' => [Metrics::FRIENDSHIPS_NEW => ['' => 1]]], $interactions->flows('2026-02-01', '2026-02-05'));
        $this->assertSame([], $interactions->flows('2026-02-04', '2026-02-05'));

        // Recorded with the other figures, and in the tab.
        $this->assertSame(1, (new Collector())->flows('2026-02-01', '2026-02-05')['2026-02-03'][Metrics::FRIENDSHIPS_NEW]['']);
        $data = (new Report('30d', $this->module()))->tab(Report::TAB_INTERACTIONS);
        $this->assertSame(['friendships'], array_column($data['charts'], 'id'));
        $this->assertCount(2, $data['alerts']);
    }

    public function testAnEnabledModuleWithoutItsTablesIsReportedAndTheOthersGoOn(): void
    {
        Yii::$app->getModule('friendship')->settings->set('enable', 1);
        Yii::$app->db->createCommand()->insert('user_friendship', ['user_id' => 1, 'friend_user_id' => 2, 'created_at' => '2026-02-01 10:00:00'])->execute();
        Yii::$app->db->createCommand()->insert('user_friendship', ['user_id' => 2, 'friend_user_id' => 1, 'created_at' => '2026-02-01 11:00:00'])->execute();
        // Mail and reportcontent "enabled", but their tables do not exist.
        $interactions = new class($this->module()) extends Interactions {
            protected function moduleState(string $id): string
            {
                return self::STATE_ACTIVE;
            }
        };

        $this->assertSame(Interactions::STATE_BROKEN, $interactions->status()[Interactions::SOURCE_MESSAGES]);
        $this->assertSame(Interactions::STATE_BROKEN, $interactions->status()[Interactions::SOURCE_REPORTS]);
        $this->assertSame(['2026-02-01' => [Metrics::FRIENDSHIPS_NEW => ['' => 1]]], $interactions->flows(null, '2026-02-05'));
        $this->assertSame([], $interactions->totals());
        $alerts = $interactions->alerts();
        $this->assertCount(2, $alerts);
        $this->assertSame(['warning', 'warning'], array_column($alerts, 'level'));
        $this->assertStringContainsString('cannot be read', $alerts[0]['text']);
    }

    public function testWhoJoinsOrLeavesAConversationIsNotAMessage(): void
    {
        $mail = new class($this->module()) extends Interactions {
            protected function moduleState(string $id): string
            {
                return $id === 'mail' ? self::STATE_ACTIVE : self::STATE_MISSING;
            }
        };
        $db = Yii::$app->db;
        // With the column "type" (0 message, 1 joined, 2 left) and without
        // it (old versions of Mail: every entry is a message).
        foreach ([[true, 2, 1], [false, 5, 3]] as [$typed, $messages, $senders]) {
            $db->createCommand('CREATE TEMPORARY TABLE message (id INT PRIMARY KEY AUTO_INCREMENT, created_at DATETIME)')->execute();
            $db->createCommand('CREATE TEMPORARY TABLE message_entry (id INT PRIMARY KEY AUTO_INCREMENT, user_id INT, created_at DATETIME'
                . ($typed ? ', type TINYINT NOT NULL DEFAULT 0' : '') . ')')->execute();
            try {
                foreach ([[1, 0], [1, 0], [2, 1], [3, 1], [3, 2]] as [$user, $type]) {
                    $db->createCommand()->insert('message_entry', ['user_id' => $user, 'created_at' => '2026-02-01 10:00:00']
                        + ($typed ? ['type' => $type] : []))->execute();
                }
                $this->assertSame(['2026-02-01' => [Metrics::MESSAGES_NEW => ['' => $messages], Metrics::MESSAGES_SENDERS => ['' => $senders]]],
                    (clone $mail)->flows(null, '2026-02-05'));
            } finally {
                $db->createCommand('DROP TEMPORARY TABLE message_entry')->execute();
                $db->createCommand('DROP TEMPORARY TABLE message')->execute();
                $db->schema->refreshTableSchema('message_entry');
                $db->schema->refreshTableSchema('message');
            }
        }
    }
}
