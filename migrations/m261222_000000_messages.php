<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\Migration;
use yii\db\Query;

/**
 * Update from 1.0.2 and 1.0.3: who joined or left a conversation of the
 * module Mail was counted as a private message and as a sender. The values
 * already stored for those days are corrected, the measured ones too: the
 * rebuild of the history would not touch them.
 *
 * Nothing to do on a new installation or without Mail. HumHub runs it once.
 */
class m261222_000000_messages extends Migration
{
    public function safeUp()
    {
        try {
            $this->correct();
        } catch (\Throwable $e) {
            // Tables of another module: they never stop the update.
            Yii::error($e, 'community-insights');
        }

        return true;
    }

    public function safeDown()
    {
        return true;
    }

    private function correct(): void
    {
        $table = 'community_insights_daily';
        $metrics = ['messages.new', 'messages.senders'];
        $stored = [];
        foreach ((new Query())->select(['day', 'metric', 'value'])->from($table)->where(['metric' => $metrics, 'dimension' => ''])->each(1000) as $row) {
            $stored[$row['day']][$row['metric']] = (int)$row['value'];
        }
        if ($stored === [] || $this->db->schema->getTableSchema('message_entry', true)?->getColumn('type') === null) {
            return;
        }
        // Type 0 is a message; the others say who joined or left.
        $days = (new Query())
            ->select([
                'day' => 'DATE(created_at)',
                'messages' => 'SUM(CASE WHEN type = 0 THEN 1 ELSE 0 END)',
                'others' => 'SUM(CASE WHEN type = 0 THEN 0 ELSE 1 END)',
                'senders' => 'COUNT(DISTINCT CASE WHEN type = 0 THEN user_id END)',
            ])
            ->from('message_entry')
            ->where(['>=', 'created_at', min(array_keys($stored))])
            ->groupBy('day')
            ->having('others > 0')
            ->all();
        foreach ($days as $day) {
            $old = $stored[$day['day']] ?? [];
            // Never below what still exists: a value already right stays,
            // and messages deleted since then are still counted.
            $new = [
                'messages.new' => max((int)$day['messages'], ($old['messages.new'] ?? 0) - (int)$day['others']),
                'messages.senders' => (int)$day['senders'],
            ];
            foreach ($new as $metric => $value) {
                if (isset($old[$metric]) && $value < $old[$metric]) {
                    $this->update($table, ['value' => $value], ['day' => $day['day'], 'metric' => $metric, 'dimension' => '']);
                }
            }
        }
    }
}
