<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use communityInsights\WarningsCommand;
use humhub\modules\communityInsights\models\ActiveDay;
use humhub\modules\communityInsights\services\Answers;
use humhub\modules\communityInsights\services\Backfill;
use humhub\modules\communityInsights\services\Engagement;
use humhub\modules\communityInsights\services\Exporter;
use humhub\modules\communityInsights\services\People;
use humhub\modules\communityInsights\services\Report;
use humhub\modules\communityInsights\services\Sampler;
use humhub\modules\communityInsights\services\Series;
use humhub\modules\communityInsights\services\Snapshot;
use humhub\modules\communityInsights\services\SpaceStats;
use humhub\modules\content\models\Content;
use humhub\modules\space\models\Membership;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use Yii;

/**
 * Every grouped query of the module: nothing for the database to remark, and
 * the figures are the ones counted here row by row, without SQL.
 */
class QueriesTest extends InsightsTestCase
{
    private const NOW = '2026-02-20 12:00:00';
    private const RANGES = ['30d', '90d', '1y', '2026-01-14_2026-02-19', '2025-01-15_2026-02-19'];

    private int $group;
    private int $container;
    /** @var array<int, array{0: int, 1: string}> user, day */
    private array $active = [];
    /** @var array<string, array<int, array{author: int, at: string, content?: int}>> */
    private array $made = ['content' => [], 'comment' => [], 'like' => []];
    /** @var array<int, int> */
    private array $enabled = [1, 2, 3, 4, 5, 6];

    protected function _before()
    {
        parent::_before();
        $db = Yii::$app->db;
        foreach (['like', 'comment'] as $table) {
            $db->createCommand()->delete($table)->execute();
        }
        $db->createCommand()->update('content', ['created_at' => '2020-01-01 00:00:00', 'state' => Content::STATE_DRAFT])->execute();
        $db->createCommand()->update('user', ['created_at' => '2020-01-01 00:00:00', 'status' => User::STATUS_ENABLED])->execute();
        $db->createCommand()->insert('group', ['name' => 'Counted'])->execute();
        $this->group = (int)$db->getLastInsertID();
        foreach ([1, 2, 3, 4, 5, 6] as $user) {
            $db->createCommand()->insert('group_user', ['group_id' => $this->group, 'user_id' => $user])->execute();
        }
        // Active, then disabled.
        $db->createCommand()->update('user', ['status' => User::STATUS_DISABLED], ['id' => 6])->execute();
        $this->enabled = [1, 2, 3, 4, 5];
        $this->module()->settings->set('firstDay', '2025-12-20');
        $this->container = (int)Space::findOne(['id' => 1])->contentcontainer_id;

        mt_srand(8);
        $days = [];
        for ($i = 0; $i < 90; $i++) {
            $days[mt_rand(1, 7) . ' ' . $this->moment(62, 1, 'Y-m-d')] = true;
        }
        foreach (array_keys($days) as $key) {
            [$user, $day] = explode(' ', $key);
            $db->createCommand()->insert(ActiveDay::tableName(), ['day' => $day, 'user_id' => $user])->execute();
            $this->active[] = [(int)$user, $day];
        }
        $post = (string)$db->createCommand('SELECT object_model FROM content WHERE object_model LIKE \'%Post\' LIMIT 1')->queryScalar();
        for ($i = 0; $i < 60; $i++) {
            $row = ['author' => mt_rand(1, 6), 'at' => $this->moment(420, 0)];
            $db->createCommand()->insert('content', ['guid' => 'queries-' . $i, 'object_model' => $post, 'object_id' => 900000 + $i, 'visibility' => 1,
                'state' => Content::STATE_PUBLISHED, 'contentcontainer_id' => $this->container, 'created_at' => $row['at'], 'created_by' => $row['author']])->execute();
            $this->made['content'][(int)$db->getLastInsertID()] = $row;
        }
        for ($i = 0; $i < 160; $i++) {
            $table = $i % 2 ? 'comment' : 'like';
            $id = array_rand($this->made['content']);
            // Half of them soon after the content, for the answers.
            $at = $i % 4 < 2 ? date('Y-m-d H:i:s', strtotime($this->made['content'][$id]['at']) + mt_rand(60, 9 * 86400)) : $this->moment(420, 0);
            $author = mt_rand(1, 6);
            $row = ['content_id' => $id, 'created_at' => $at, 'created_by' => $author];
            $db->createCommand()->insert($table, $table === 'comment' ? $row + ['message' => 'x'] : $row)->execute();
            $this->made[$table][] = ['author' => $author, 'at' => $at, 'content' => $id];
        }
    }

    protected function _after()
    {
        Yii::$app->db->commandMap['mysql'] = 'yii\db\Command';
        parent::_after();
    }

    public function testTheDatabaseHasNothingToRemark(): void
    {
        $db = Yii::$app->db;
        $db->commandMap[$db->driverName] = WarningsCommand::class;
        // The check itself works: "day" is a column and an alias.
        WarningsCommand::$warnings = [];
        $db->createCommand('SELECT DATE(day) - INTERVAL 1 DAY AS day, COUNT(*) FROM ' . ActiveDay::tableName() . ' GROUP BY day')->queryAll();
        $this->assertCount(1, WarningsCommand::$warnings);
        WarningsCommand::$warnings = [];
        WarningsCommand::$queries = 0;

        $module = $this->module();
        $module->settings->set('recordDevices', 1);
        $this->session(1, time());
        (new Sampler($module))->sampleIfDue();
        (new Backfill($module))->run(true);
        (new Snapshot($module))->run();
        $this->becomeUser('Admin');
        foreach (self::RANGES as $range) {
            foreach (Report::TABS as $tab) {
                (new Report($range, $module, strtotime(self::NOW), true))->tab($tab);
            }
            (new Report($range, $module, strtotime(self::NOW), true, $this->group))->tab(Report::TAB_GROUPS);
            (new Report($range, $module, strtotime(self::NOW)))->contentLists();
            (new SpaceStats($this->series($range)))->report(Space::findOne(['id' => 1]));
        }
        (new Engagement())->publishingHeatmap(90);
        unlink((new Exporter($module))->export('all', '90d', Exporter::FORMAT_XLSX, null, true)['path']);

        $this->assertGreaterThan(100, WarningsCommand::$queries);
        $this->assertSame([], WarningsCommand::$warnings);
    }

    public function testTheFiguresOfTheUsersAreTheOnesCountedByHand(): void
    {
        foreach (self::RANGES as $range) {
            foreach ([null, $this->group] as $group) {
                $series = $this->series($range);
                $people = new People($series, $group);
                $label = $range . ' ' . ($group === null ? 'all' : 'group');
                $in = static fn(int $user): bool => $group === null || $user <= 6;
                $active = array_filter($this->active, fn(array $row) => $in($row[0]) && ($row[0] === 7 || in_array($row[0], $this->enabled, true)));

                $data = $people->active(62);
                foreach ($series->buckets() as $i => $bucket) {
                    if ($data['periods'][$i] !== null) {
                        $users = array_filter($active, static fn(array $row) => $row[1] >= $bucket['start'] && $row[1] <= min($bucket['end'], $series->lastEnded));
                        $this->assertSame(count(array_unique(array_column($users, 0))), $data['periods'][$i], $label . ' active ' . $bucket['start']);
                    }
                }
                $this->assertNotEmpty(array_filter($data['periods']), $label);
                $month = array_filter($active, static fn(array $row) => $row[1] >= '2026-01-21' && $row[1] <= '2026-02-19');
                $this->assertSame(count(array_unique(array_column($month, 0))), $data['month'], $label);
                $this->assertEqualsWithDelta(count($month) / 30, $data['day'], 0.0001);

                $participation = $people->participation()['periods'];
                foreach ($series->buckets() as $i => $bucket) {
                    $who = [];
                    foreach ($this->made as $table => $rows) {
                        $rows = $this->within($rows, $bucket, $series);
                        $who[$table] = array_unique(array_column($rows, 'author'));
                        if ($bucket['start'] <= $series->lastEnded) {
                            $this->assertSame(count($rows), $people->createdPerPeriod($table)[$i], "$label $table " . $bucket['start']);
                        }
                    }
                    if ($bucket['start'] > $series->lastEnded) {
                        continue;
                    }
                    $wrote = array_unique([...$who['content'], ...$who['comment']]);
                    $this->assertSame([count($wrote), count(array_diff($who['like'], $wrote))],
                        [$participation[People::WROTE][$i], $participation[People::REACTED][$i]], $label . ' wrote ' . $bucket['start']);
                }
            }
        }
        // Never more active users than members.
        $row = array_column((new People($this->series('30d')))->byGroup(62), null, 0)['Counted'];
        $this->assertSame(5, $row[1]);
        $this->assertLessThanOrEqual($row[1], $row[2]);
        $this->assertSame((new People($this->series('30d'), $this->group))->active(62)['month'], $row[2]);
    }

    public function testTheFiguresOfASpaceAndTheAnswersAreTheOnesCountedByHand(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('space_membership', ['space_id' => 1])->execute();
        foreach ([1, 2, 3, 6] as $user) {
            $db->createCommand()->insert('space_membership', ['space_id' => 1, 'user_id' => $user, 'status' => Membership::STATUS_MEMBER, 'created_at' => '2026-02-01 10:00:00'])->execute();
        }
        foreach (self::RANGES as $range) {
            $series = $this->series($range);
            $report = (new SpaceStats($series))->report(Space::findOne(['id' => 1]));
            $charts = array_column($report['charts'], null, 'id');
            $authors = $charts['space-authors']['series'][0]['values'] ?? end($report['charts'])['series'][0]['values'];
            $kpis = array_column($report['kpis'], 'value');
            // User 6 is disabled: HumHub does not show them among the members.
            $this->assertSame([3, 3], array_slice($kpis, 0, 2), $range);
            $sums = [];
            foreach (['content', 'comment', 'like'] as $n => $table) {
                $sums[$table] = 0;
                foreach ($series->buckets() as $i => $bucket) {
                    $count = count($this->within($this->made[$table], $bucket, $series));
                    $sums[$table] += $count;
                    if ($bucket['start'] <= $series->lastEnded) {
                        $this->assertSame($count, $charts['space-activity']['series'][$n]['values'][$i], "$range $table " . $bucket['start']);
                    }
                }
            }
            $this->assertSame(array_values($sums), array_slice($kpis, 2, 3), $range);
            foreach ($series->buckets() as $i => $bucket) {
                if ($bucket['start'] <= $series->lastEnded) {
                    $who = array_column(array_merge(...array_map(fn(array $rows) => $this->within($rows, $bucket, $series), array_values($this->made))), 'author');
                    $this->assertSame(count(array_unique($who)), $authors[$i], $range . ' authors ' . $bucket['start']);
                }
            }

            // The answers of other users within 7 days, on content whose 7 days have passed.
            $data = (new Answers($series))->compute();
            $total = $answered = 0;
            $minutes = [];
            foreach ($this->made['content'] as $id => $content) {
                $day = substr($content['at'], 0, 10);
                if ($day < $series->from || $day > min($series->to, '2026-02-12')) {
                    continue;
                }
                $total++;
                $first = [];
                foreach ([...$this->made['comment'], ...$this->made['like']] as $row) {
                    $after = strtotime($row['at']) - strtotime($content['at']);
                    if ($row['content'] === $id && $row['author'] !== $content['author'] && $after >= 0 && $after < 7 * 86400) {
                        $first[] = $after;
                    }
                }
                if ($first !== []) {
                    $answered++;
                    $minutes[] = intdiv(min($first), 60);
                }
            }
            $this->assertSame([$total, $answered], [$data['total'], $data['answered']], $range);
            sort($minutes);
            $n = count($minutes);
            $this->assertEqualsWithDelta(($minutes[intdiv($n - 1, 2)] + $minutes[intdiv($n, 2)]) / 2, $data['minutes'], 1, $range);
        }
    }

    /**
     * @param array<int, array{author: int, at: string}> $rows
     * @param array{start: string, end: string} $bucket
     */
    private function within(array $rows, array $bucket, Series $series): array
    {
        return array_filter($rows, static fn(array $row) => substr($row['at'], 0, 10) >= $bucket['start']
            && substr($row['at'], 0, 10) <= min($bucket['end'], $series->lastEnded));
    }

    private function moment(int $from, int $to, string $format = 'Y-m-d H:i:s'): string
    {
        return date($format, mt_rand(strtotime(self::NOW . " -$from days"), strtotime(self::NOW . " -$to days")));
    }

    private function series(string $range): Series
    {
        return new Series($range, strtotime(self::NOW));
    }
}
