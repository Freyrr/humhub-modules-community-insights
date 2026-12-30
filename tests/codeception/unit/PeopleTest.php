<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\admin\permissions\ManageSpaces;
use humhub\modules\communityInsights\models\ActiveDay;
use humhub\modules\communityInsights\services\ContentLists;
use humhub\modules\communityInsights\services\Exporter;
use humhub\modules\communityInsights\services\Metrics;
use humhub\modules\communityInsights\services\People;
use humhub\modules\communityInsights\services\Report;
use humhub\modules\communityInsights\services\Series;
use humhub\modules\content\models\Content;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use Yii;

/**
 * Who writes and who only likes, the new users, the groups, and the lists of
 * content.
 */
class PeopleTest extends InsightsTestCase
{
    private const NOW = '2026-02-20 12:00:00';

    protected function _before()
    {
        parent::_before();
        foreach (['content', 'comment', 'like', 'user'] as $table) {
            Yii::$app->db->createCommand()->update($table, ['created_at' => '2020-01-01 00:00:00'])->execute();
        }
    }

    public function testWhoWritesIsNotAmongWhoOnlyLikes(): void
    {
        $post = $this->content('2026-02-10 10:00:00', 1);
        $this->comment($post, 2, '2026-02-10 11:00:00');
        $this->like($post, 2, '2026-02-10 12:00:00');
        $this->like($post, 3, '2026-02-10 12:00:00');
        // Another day the same user writes: a writer of the 30 days, one who only likes on the 10.
        $this->comment($post, 3, '2026-02-11 12:00:00');
        $this->like($post, 4, '2026-02-11 12:00:00');
        // A draft is not written yet, today has not ended.
        $this->content('2026-02-11 10:00:00', 5, Content::STATE_DRAFT);
        $this->comment($post, 6, '2026-02-20 09:00:00');

        $series = $this->series('30d');
        $data = (new People($series))->participation();
        $this->assertSame([People::WROTE => 3, People::REACTED => 1], $data['last']);
        $wrote = array_combine($series->keys(), $data['periods'][People::WROTE]);
        $liked = array_combine($series->keys(), $data['periods'][People::REACTED]);
        $this->assertSame([2, 1, 0, null], [$wrote['2026-02-10'], $wrote['2026-02-11'], $wrote['2026-02-12'], $wrote['2026-02-20']]);
        $this->assertSame([1, 1], [$liked['2026-02-10'], $liked['2026-02-11']]);

        // Per week, per month and with a first period cut short: each once.
        foreach (['1y', '2026-02-10_2026-02-19', '2025-01-15_2026-02-19', '2025-09-10_2026-02-19', 'all'] as $range) {
            $this->value('2025-12-17', Metrics::USERS_TOTAL, 1);
            $series = $this->series($range);
            $data = (new People($series))->participation();
            $expected = $series->step === Series::STEP_DAY ? [3, 2] : [3, 1];
            $this->assertSame($expected, array_map('array_sum', array_values($data['periods'])), $range);
        }
    }

    public function testTheFirstSevenDaysOfTheNewUsers(): void
    {
        $post = $this->content('2020-01-01 10:00:00', 1);
        // Registered on the 2: writes on the last minute of the 7 days.
        $this->registered(2, '2026-02-02 10:00:00');
        $this->comment($post, 2, '2026-02-09 09:59:00');
        // Too late; only a like; nothing; not allowed in yet.
        $this->registered(3, '2026-02-02 10:00:00');
        $this->comment($post, 3, '2026-02-09 10:00:00');
        $this->registered(4, '2026-02-03 10:00:00');
        $this->like($post, 4, '2026-02-03 10:05:00');
        $this->registered(5, '2026-02-04 10:00:00', User::STATUS_NEED_APPROVAL);
        // Their 7 days have not passed.
        $this->registered(6, '2026-02-13 00:00:00');

        foreach (['30d', '90d', '1y', '2026-02-01_2026-02-15', '2025-01-20_2026-02-19'] as $range) {
            $data = (new People($this->series($range)))->activation();
            $this->assertSame([3, 1], [$data['total'], $data['wrote']], $range);
        }
        $series = $this->series('30d');
        $periods = (new People($series))->activation()['periods'];
        $i = array_search('2026-02-02', $series->keys(), true);
        $this->assertSame([1, 0, 1], [$periods[People::WROTE][$i], $periods[People::REACTED][$i], $periods[People::NOTHING][$i]]);
        $this->assertSame([0, null], [$periods[People::WROTE][$i + 10], $periods[People::WROTE][$i + 11]]);

        // Three users give no percentage.
        $kpi = $this->kpi((new Report('30d', $this->module(), strtotime(self::NOW)))->tab(Report::TAB_USERS), 'New users who write');
        $this->assertSame([null, '1 of 3: too few for a percentage'], [$kpi['value'], $kpi['hint']]);
    }

    public function testTheFiguresOfAGroup(): void
    {
        $group = $this->group('Readers', [1, 2, 3, 4, 5]);
        $small = $this->group('Small', [1, 2]);
        $groups = People::groups();
        $this->assertSame('Readers', $groups[$group]);
        $this->assertArrayNotHasKey($small, $groups);

        $post = $this->content('2026-02-10 10:00:00', 1);
        $this->comment($post, 2, '2026-02-10 11:00:00');
        $this->like($post, 3, '2026-02-10 11:00:00');
        // Not in the group.
        $this->content('2026-02-10 10:00:00', 6);
        $this->comment($post, 6, '2026-02-10 11:00:00');
        // 30 days before, for the comparison.
        $this->content('2026-01-05 10:00:00', 1);
        $this->module()->settings->set('firstDay', '2025-12-01');
        Yii::$app->db->createCommand()->update('user', ['status' => User::STATUS_ENABLED], ['id' => 6])->execute();
        foreach ([1, 2, 6] as $user) {
            Yii::$app->db->createCommand()->insert(ActiveDay::tableName(), ['day' => '2026-02-18', 'user_id' => $user])->execute();
        }

        $series = $this->series('30d');
        $all = new People($series);
        $one = new People($series, $group);
        $this->assertSame([2, 1], [$all->created('content', $series->from, $series->lastEnded), $one->created('content', $series->from, $series->lastEnded)]);
        $this->assertSame([3, 2], [$all->active(400)['month'], $one->active(400)['month']]);
        $this->assertSame([3, 2], [$all->participation()['last'][People::WROTE], $one->participation()['last'][People::WROTE]]);
        $this->assertSame(1, array_sum($one->createdPerPeriod('comment')));
        // No longer kept, or not recorded: not 0.
        $this->assertNull($one->active(10)['month']);

        $rows = array_column($all->byGroup(400), null, 0);
        $this->assertSame(['Readers', 5, 2, 2, 1, 1, 1], $rows['Readers']);
        $this->assertArrayNotHasKey('Small', $rows);

        $tab = (new Report('30d', $this->module(), strtotime(self::NOW), false, $group))->tab(Report::TAB_GROUPS);
        $this->assertSame([], $tab['alerts']);
        $this->assertSame([5, 2, 2], array_column(array_slice($tab['kpis'], 0, 3), 'value'));
        $new = $this->kpi($tab, Metrics::label(Metrics::CONTENT_NEW));
        $this->assertSame([1, 'Last 30 days (1 in the previous one)'], [$new['value'], $new['hint']]);

        $file = (new Exporter($this->module()))->export(Report::TAB_GROUPS, '30d', Exporter::FORMAT_XLSX, strtotime(self::NOW), false, $group);
        $book = (new Xlsx())->load($file['path']);
        unlink($file['path']);
        $this->assertStringContainsString('groups-' . $group, $file['name']);
        $this->assertStringContainsString('"Group","Readers"', json_encode($book->getSheetByName('Notes')->toArray()));
        $this->assertNotNull($book->getSheetByName('Groups compared'));
    }

    public function testAnActiveUserIsCountedOncePerWeekAndMonth(): void
    {
        $group = $this->group('Readers', [1, 2, 3, 4, 5]);
        $this->module()->settings->set('firstDay', '2025-12-01');
        // Enabled, not in the group.
        Yii::$app->db->createCommand()->update('user', ['status' => User::STATUS_ENABLED], ['id' => 6])->execute();
        // Five days of the week of the 9: user 1. One day: user 2, and 6 who is not in the group.
        foreach ([[1, 9], [1, 10], [1, 11], [1, 12], [1, 13], [2, 11], [6, 11], [1, 17]] as [$user, $day]) {
            Yii::$app->db->createCommand()->insert(ActiveDay::tableName(), ['day' => sprintf('2026-02-%02d', $day), 'user_id' => $user])->execute();
        }
        $this->value('2025-12-17', Metrics::USERS_TOTAL, 1);
        $read = fn(string $range, ?int $of): array
            => array_combine(($s = $this->series($range))->keys(), (new People($s, $of))->active(400)['periods']);

        foreach ([[$group, 2], [null, 3]] as [$of, $users]) {
            $weeks = $read('1y', $of);
            $this->assertSame([$users, 1], [$weeks['2026-02-09'], $weeks['2026-02-16']]);
            $this->assertSame($users, $read('all', $of)['2026-02-01']);
            $days = $read('30d', $of);
            $this->assertSame([1, $users, 0], [$days['2026-02-09'], $days['2026-02-11'], $days['2026-02-14']]);
            // A custom period that starts within the week.
            $this->assertSame($users, $read('2025-10-08_2026-02-19', $of)['2026-02-09']);
        }

        // The same in the chart and in the export of the tab.
        $file = (new Exporter($this->module()))->export(Report::TAB_GROUPS, '1y', Exporter::FORMAT_CSV, strtotime(self::NOW), false, $group);
        $lines = array_map(static fn(string $line) => str_getcsv($line, ',', '"', ''), file($file['path'], FILE_IGNORE_NEW_LINES));
        unlink($file['path']);
        $column = array_filter($lines[0], static fn(string $name) => stripos($name, 'active') !== false);
        $this->assertCount(1, $column, json_encode($lines[0]));
        $this->assertSame('2', array_column($lines, array_key_first($column), 0)['2026-02-09']);
    }

    public function testTheUsersWithoutTheAccountsThatCannotSignIn(): void
    {
        $this->value('2026-02-19', Metrics::USERS_TOTAL, 91);
        $this->value('2026-02-19', Metrics::USERS_STATUS, 86, 'enabled');
        $this->value('2026-02-19', Metrics::USERS_STATUS, 5, 'need_approval');
        foreach ([Report::TAB_OVERVIEW, Report::TAB_USERS] as $tab) {
            $kpi = (new Report('30d', $this->module(), strtotime(self::NOW)))->tab($tab)['kpis'][0];
            $this->assertSame(['Enabled users', 86], [$kpi['label'], $kpi['value']]);
            $this->assertStringStartsWith('91 accounts', $kpi['hint']);
        }
    }

    public function testACohortOfOneUserHasNoPercentage(): void
    {
        $this->value('2026-02-19', Metrics::COHORT_SIZE, 1, '2026-01');
        $this->value('2026-02-19', Metrics::COHORT_ACTIVE, 100, '2026-01');
        $this->value('2026-02-19', Metrics::COHORT_SIZE, 5, '2025-12');
        $this->value('2026-02-19', Metrics::COHORT_ACTIVE, 60, '2025-12');
        $this->registered(2, '2026-01-10 10:00:00');
        $this->value('2026-01-31', Metrics::COHORT_ACTIVE, 100, '2026-01');

        $tables = array_column((new Report('30d', $this->module(), strtotime(self::NOW)))->tab(Report::TAB_ENGAGEMENT)['tables'], null, 'id');
        $this->assertSame([['2026-01', 1, null], ['2025-12', 5, 60]], $tables['cohorts']['rows']);
        $this->assertSame(['2026-01', null], array_slice($tables['cohorts-triangle']['rows'][0], 0, 2));
    }

    public function testTheListsShowOnlyWhatTheUserCanOpen(): void
    {
        $member = User::findOne(['username' => 'User1']);
        $other = User::findOne(['username' => 'User2']);
        $hidden = null;
        foreach (Space::find()->all() as $space) {
            if (!$space->isMember($member->id) && $space->visibility !== Space::VISIBILITY_NONE) {
                $hidden = $space;
            }
        }
        $this->assertNotNull($hidden);
        $this->becomeUser('Admin');
        $public = $this->post($hidden, 'Everybody <b>sees</b> this', Content::VISIBILITY_PUBLIC, $other->id);
        $private = $this->post($hidden, 'Only for the members', Content::VISIBILITY_PRIVATE, $other->id);
        $alone = $this->post($hidden, 'Nobody answered', Content::VISIBILITY_PUBLIC, $other->id);
        $secret = $this->post($hidden, 'Nobody answered in private', Content::VISIBILITY_PRIVATE, $other->id);
        foreach ([$public, $private] as $content) {
            $this->comment($content, 1, '2026-02-11 10:00:00');
        }
        // Of the author: not an answer.
        $this->comment($alone, $other->id, '2026-02-11 10:00:00');

        $this->becomeUser('User1');
        $lists = new ContentLists($this->series('30d'));
        $most = $lists->mostAnswered();
        $none = $lists->unanswered();
        $this->assertCount(1, $most['rows']);
        $this->assertStringContainsString('this', $most['rows'][0][0]);
        $this->assertSame([$hidden->name, '2026-02-10', 1, 0], array_slice($most['rows'][0], 1));
        $this->assertStringContainsString('Nobody answered', $none['rows'][0][0]);
        $this->assertCount(1, $none['rows']);
        $this->assertCount(1, $none['links']);

        // HumHub lets everybody see the public content of a private space,
        // but not the space: neither its name nor a link that is not found.
        $hidden->updateAttributes(['visibility' => Space::VISIBILITY_NONE]);
        $this->assertSame([[], []], [$lists->mostAnswered()['rows'], $lists->unanswered()['rows']]);
        self::setGroupPermission(2, ManageSpaces::class);
        $this->assertSame([[], []], [$lists->mostAnswered()['rows'], $lists->unanswered()['rows']]);
        $this->becomeUser('Admin');
        $this->assertCount(2, $lists->mostAnswered()['rows']);
        $this->becomeUser('User1');

        // Never in a file, and nothing for a guest.
        $tab = (new Report('30d', $this->module(), strtotime(self::NOW)))->tab(Report::TAB_CONTENT);
        $this->assertSame(['content-types'], array_column($tab['tables'], 'id'));
        Yii::$app->user->logout();
        $this->assertSame([], $lists->mostAnswered()['rows']);
    }

    private function series(string $range): Series
    {
        return new Series($range, strtotime(self::NOW));
    }

    private function kpi(array $tab, string $label): array
    {
        return array_column($tab['kpis'], null, 'label')[$label];
    }

    private function registered(int $user, string $at, int $status = User::STATUS_ENABLED): void
    {
        Yii::$app->db->createCommand()->update('user', ['created_at' => $at, 'status' => $status], ['id' => $user])->execute();
    }

    private function group(string $name, array $users): int
    {
        Yii::$app->db->createCommand()->insert('group', ['name' => $name])->execute();
        $id = (int)Yii::$app->db->getLastInsertID();
        Yii::$app->db->createCommand()->update('user', ['status' => User::STATUS_ENABLED], ['id' => $users])->execute();
        foreach ($users as $user) {
            Yii::$app->db->createCommand()->insert('group_user', ['group_id' => $id, 'user_id' => $user])->execute();
        }

        return $id;
    }

    private function post(Space $space, string $text, int $visibility, int $author): int
    {
        $post = new Post($space, $visibility, ['message' => $text]);
        $post->save(false);
        Yii::$app->db->createCommand()->update('content', ['created_at' => '2026-02-10 10:00:00', 'created_by' => $author, 'visibility' => $visibility], ['id' => $post->content->id])->execute();

        return (int)$post->content->id;
    }

    private function content(string $at, int $user, int $state = Content::STATE_PUBLISHED): int
    {
        static $n = 900000;
        Yii::$app->db->createCommand()->insert('content', ['guid' => 'people-' . (++$n) . mt_rand(), 'object_model' => Post::class,
            'object_id' => $n, 'visibility' => 1, 'state' => $state, 'contentcontainer_id' => null, 'created_at' => $at, 'created_by' => $user])->execute();

        return (int)Yii::$app->db->getLastInsertID();
    }

    private function comment(int $content, int $user, string $at): void
    {
        Yii::$app->db->createCommand()->insert('comment', ['content_id' => $content, 'message' => 'x', 'created_at' => $at, 'created_by' => $user])->execute();
    }

    private function like(int $content, int $user, string $at): void
    {
        Yii::$app->db->createCommand()->insert('like', ['content_id' => $content, 'content_addon_record_id' => null, 'created_at' => $at, 'created_by' => $user])->execute();
    }
}
