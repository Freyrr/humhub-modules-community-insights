<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\communityInsights\services\Answers;
use humhub\modules\communityInsights\services\Exporter;
use humhub\modules\communityInsights\services\Report;
use humhub\modules\communityInsights\services\Series;
use humhub\modules\content\models\Content;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use Yii;
use yii\db\Query;

/**
 * How much content gets an answer, and how fast.
 */
class AnswersTest extends InsightsTestCase
{
    private const NOW = '2026-02-20 12:00:00';

    protected function _before()
    {
        parent::_before();
        foreach (['content', 'comment', 'like'] as $table) {
            Yii::$app->db->createCommand()->update($table, ['created_at' => '2020-01-01 00:00:00'])->execute();
        }
    }

    public function testTheFirstAnswerOfAnotherUserWithinSevenDays(): void
    {
        // Answered after 10 minutes, by a comment before a like.
        $a = $this->content('2026-02-02 10:00:00');
        $this->comment($a, 2, '2026-02-02 10:10:00');
        $this->like($a, 3, '2026-02-02 11:00:00');
        $this->comment($a, 3, '2026-02-02 12:00:00');
        // Liked after 30 minutes, commented after 60: with a comment, first answer after 30.
        $b = $this->content('2026-02-03 10:00:00');
        $this->like($b, 2, '2026-02-03 10:30:00');
        $this->comment($b, 2, '2026-02-03 11:00:00');
        // Only a like, on the last minute of the 7 days.
        $c = $this->content('2026-02-04 10:00:00');
        $this->like($c, 2, '2026-02-11 09:59:00');
        // None of these is an answer: the author, too late, a like on a comment.
        $d = $this->content('2026-02-05 10:00:00');
        $this->comment($d, 1, '2026-02-05 10:05:00');
        $this->like($d, 1, '2026-02-05 10:05:00');
        $this->comment($d, 2, '2026-02-12 10:00:00');
        $e = $this->content('2026-02-05 11:00:00');
        $this->like($e, 2, '2026-02-05 11:05:00', $this->record());
        // Not published: not counted.
        $this->content('2026-02-05 12:00:00', Content::STATE_DRAFT);

        $answers = $this->compute('30d');
        $this->assertSame([5, 3], [$answers['total'], $answers['answered']]);
        // 10, 30 and 10079 minutes: the one in the middle.
        $this->assertSame(30, $answers['minutes']);
        $this->assertSame([2, 1, 2], array_map('array_sum', array_values($answers['periods'])));

        // With four answers, the average of the two in the middle.
        $f = $this->content('2026-02-06 10:00:00');
        $this->comment($f, 2, '2026-02-06 10:50:00');
        $this->assertSame(40, $this->compute('30d')['minutes']);
    }

    public function testContentIsCountedOnceItsDaysHavePassed(): void
    {
        // Today is February 20: the content of the 12 had its 7 days on the 19.
        $this->content('2026-02-12 23:59:00');
        $recent = $this->content('2026-02-13 00:00:00');
        $this->comment($recent, 2, '2026-02-13 00:01:00');

        $series = new Series('30d', strtotime(self::NOW));
        $this->assertSame('2026-02-12', (new Answers($series))->lastDay());
        $answers = (new Answers($series))->compute();
        $this->assertSame([1, 0, null], [$answers['total'], $answers['answered'], $answers['minutes']]);
        $values = array_combine($series->keys(), $answers['periods'][Answers::NONE]);
        $this->assertSame([1, null], [$values['2026-02-12'], $values['2026-02-13']]);

        // A week appears when all its content can be counted.
        $series = new Series('1y', strtotime(self::NOW));
        $values = array_combine($series->keys(), (new Answers($series))->compute()['periods'][Answers::NONE]);
        $this->assertSame([0, null], [$values['2026-02-02'], $values['2026-02-09']]);

        // In a period of the past everything counts.
        $this->assertSame(1, $this->compute('2026-02-12_2026-02-12')['total']);
        $this->assertSame(0, $this->compute('2026-02-14_2026-02-19')['total']);
    }

    public function testTheSumsAreTheSameWhateverTheStep(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $day = date('Y-m-d', strtotime('2025-10-01 +' . $i . ' days'));
            $content = $this->content($day . ' 23:30:00');
            if ($i % 3 === 0) {
                $this->comment($content, 2, date('Y-m-d H:i:s', strtotime($day . ' 23:30:00 +2 hours')));
            } elseif ($i % 3 === 1) {
                $this->like($content, 2, date('Y-m-d H:i:s', strtotime($day . ' 23:30:00 +4 hours')));
            }
        }
        foreach (['2025-10-01_2025-11-29', '2025-09-01_2026-01-31', '1y'] as $range) {
            $answers = $this->compute($range);
            $this->assertSame([20, 20, 20], array_map('array_sum', array_values($answers['periods'])), $range);
            $this->assertSame([60, 40, 180], [$answers['total'], $answers['answered'], $answers['minutes']], $range);
        }
    }

    public function testTheContentTabAndItsExportShowTheAnswers(): void
    {
        $a = $this->content('2026-02-02 10:00:00');
        $this->comment($a, 2, '2026-02-02 10:10:00');
        $this->content('2026-02-02 11:00:00');
        $this->content('2026-02-02 12:00:00');

        $data = (new Report('30d', $this->module(), strtotime(self::NOW)))->tab(Report::TAB_CONTENT);
        $kpis = array_column($data['kpis'], 'value', 'label');
        $this->assertSame([33, 10], [$kpis['Content with an answer'], $kpis['Time to the first answer']]);
        $this->assertSame([], $data['alerts']);
        $this->assertContains('answers', array_column($data['charts'], 'id'));

        $file = (new Exporter($this->module()))->export(Report::TAB_CONTENT, '30d', Exporter::FORMAT_XLSX, strtotime(self::NOW));
        $book = (new Xlsx())->load($file['path']);
        unlink($file['path']);
        $header = $book->getSheet(0)->rangeToArray('A1:Z1')[0];
        $this->assertContains('Answers to the content: No answer', $header);
        $this->assertStringContainsString('in the 7 days after it', json_encode($book->getSheetByName('Notes')->toArray()));
    }

    private function compute(string $range): array
    {
        return (new Answers(new Series($range, strtotime(self::NOW))))->compute();
    }

    private function record(): int
    {
        return (int)(new Query())->from('record_map')->max('id') ?: $this->newRecord();
    }

    private function newRecord(): int
    {
        Yii::$app->db->createCommand()->insert('record_map', ['model' => 'test', 'pk' => 1])->execute();

        return (int)Yii::$app->db->getLastInsertID();
    }

    private function content(string $at, int $state = Content::STATE_PUBLISHED): int
    {
        static $n = 800000;
        Yii::$app->db->createCommand()->insert('content', ['guid' => 'answers-' . (++$n) . mt_rand(), 'object_model' => \humhub\modules\post\models\Post::class,
            'object_id' => $n, 'visibility' => 1, 'state' => $state, 'contentcontainer_id' => null, 'created_at' => $at, 'created_by' => 1])->execute();

        return (int)Yii::$app->db->getLastInsertID();
    }

    private function comment(int $content, int $user, string $at): void
    {
        Yii::$app->db->createCommand()->insert('comment', ['content_id' => $content, 'message' => 'x', 'created_at' => $at, 'created_by' => $user])->execute();
    }

    private function like(int $content, int $user, string $at, ?int $addon = null): void
    {
        Yii::$app->db->createCommand()->insert('like', ['content_id' => $content, 'content_addon_record_id' => $addon, 'created_at' => $at, 'created_by' => $user])->execute();
    }
}
