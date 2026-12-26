<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\admin\permissions\SeeAdminInformation;
use humhub\modules\communityInsights\permissions\ViewSpaceInsights;
use humhub\modules\communityInsights\services\Exporter;
use humhub\modules\communityInsights\services\Metrics;
use humhub\modules\communityInsights\services\Report;
use humhub\modules\communityInsights\services\Series;
use humhub\modules\communityInsights\services\SpaceStats;
use humhub\modules\content\models\Content;
use humhub\modules\space\models\Space;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use Yii;
use yii\db\Query;

/**
 * The figures of each space, read from the tables of HumHub.
 */
class SpaceStatsTest extends InsightsTestCase
{
    private const NOW = '2026-02-20 12:00:00';

    protected function _before()
    {
        parent::_before();
        // Everything old, then a few rows inside the last 30 days.
        $db = Yii::$app->db;
        foreach (['content', 'comment', 'like', 'space_membership'] as $table) {
            $db->createCommand()->update($table, ['created_at' => '2020-01-01 10:00:00'])->execute();
        }
    }

    public function testCountsTheActivityOfEachSpaceInThePeriod(): void
    {
        // The space of the fixtures with the most published content.
        $spaceId = (new Query())->select('s.id')->from(['s' => 'space'])
            ->innerJoin(['c' => 'content'], 'c.contentcontainer_id = s.contentcontainer_id')
            ->where(['c.state' => Content::STATE_PUBLISHED])
            ->groupBy('s.id')->orderBy(['COUNT(*)' => SORT_DESC])->limit(1)->scalar();
        $space = Space::findOne($spaceId);
        $contents = (new Query())->select('id')->from('content')
            ->where(['contentcontainer_id' => $space->contentcontainer_id, 'state' => Content::STATE_PUBLISHED])
            ->limit(2)->column();
        $this->assertCount(2, $contents, 'The fixtures have a space with published content.');
        $joined = (int)(new Query())->select('user_id')->from('space_membership')->where(['space_id' => $space->id, 'status' => 3])->scalar();
        $db = Yii::$app->db;
        $db->createCommand()->update('content', ['created_at' => '2026-02-10 10:00:00', 'created_by' => 1], ['id' => $contents[0]])->execute();
        $db->createCommand()->update('content', ['created_at' => '2026-02-10 11:00:00', 'created_by' => 2], ['id' => $contents[1]])->execute();
        $db->createCommand()->insert('comment', ['content_id' => $contents[0], 'message' => 'x', 'created_at' => '2026-02-11 10:00:00', 'created_by' => 2])->execute();
        $db->createCommand()->insert('like', ['content_id' => $contents[0], 'created_at' => '2026-02-12 10:00:00', 'created_by' => 3])->execute();
        $db->createCommand()->update('space_membership', ['created_at' => '2026-02-05 10:00:00'], ['space_id' => $space->id, 'user_id' => $joined])->execute();
        $members = (int)(new Query())->from('space_membership')->where(['space_id' => $space->id, 'status' => 3])->count();

        $stats = new SpaceStats(new Series('30d', strtotime(self::NOW)));
        $ranking = $stats->ranking(true);

        // The most active first: name, members, new members, content, comments, likes, authors.
        $this->assertSame([$space->name, $members, 1, 2, 1, 1, 3], $ranking['rows'][0]);
        $this->assertStringContainsString($space->guid, $ranking['links'][0]);
        $this->assertSame((int)Space::find()->where(['status' => [Space::STATUS_ENABLED, Space::STATUS_ARCHIVED]])->count(), $ranking['total']);

        $report = $stats->report($space);
        $this->assertSame([$members, 1, 2, 1, 1, 3], array_column($report['kpis'], 'value'));
        $byId = array_column($report['charts'], null, 'id');
        $content = $byId['space-activity']['series'][0]['values'];
        $this->assertSame(2, array_sum(array_filter($content)));
        // Authors per day: 2 on the 10th, 1 on the 11th, 1 on the 12th.
        $authors = array_combine($byId['space-authors']['keys'], $byId['space-authors']['series'][0]['values']);
        $this->assertSame([2, 1, 1], [$authors['2026-02-10'], $authors['2026-02-11'], $authors['2026-02-12']]);
        $this->assertNull($authors['2026-02-20'], 'Today is not counted yet');
        // Members at the end of each day: the one who joined on the 5th is counted from then.
        $total = array_combine($byId['space-members']['keys'], $byId['space-members']['series'][0]['values']);
        $this->assertSame($members - 1, $total['2026-02-04']);
        $this->assertSame($members, $total['2026-02-05']);
        // Today has not ended.
        $this->assertNull($total['2026-02-20']);
    }

    public function testTheFiguresAreComparedWithTheDaysBefore(): void
    {
        $now = strtotime(self::NOW);
        $space = $this->space('Büro & Co. / 2026', '2025-01-01 10:00:00', []);
        $container = $space->contentcontainer_id;
        // The period is 22 January - 20 February, counted to the 19: 29 days, from 24 December before it.
        $n = 0;
        foreach (['2026-02-19 23:59:59', '2026-01-22 00:00:00', '2026-01-21 23:59:59', '2025-12-24 00:00:00', '2025-12-25 09:00:00',
            '2025-12-23 23:59:59', '2026-02-20 01:00:00'] as $at) {
            Yii::$app->db->createCommand()->insert('content', ['guid' => 'cmp-' . (++$n), 'object_model' => 'x', 'object_id' => 900000 + $n,
                'visibility' => 1, 'state' => Content::STATE_PUBLISHED, 'created_at' => $at, 'created_by' => 1 + $n % 2, 'contentcontainer_id' => $container])->execute();
        }
        $read = static fn(string $range): array => array_column((new SpaceStats(new Series($range, $now)))->report($space)['kpis'], null, 'label');
        $label = Metrics::label(Metrics::CONTENT_NEW);
        $kpis = $read('30d');
        $this->assertSame([2, 3], [$kpis[$label]['value'], $kpis[$label]['previous']]);
        $this->assertStringContainsString('(3 in the previous one)', $kpis[$label]['hint']);
        $this->assertSame(2, $kpis['Participants']['previous']);
        $this->assertNull($kpis['Members']['previous']);
        // A period since the start has none before; a space younger than the days before neither.
        $this->assertNull($read('all')[$label]['previous']);
        $space->updateAttributes(['created_at' => '2026-01-01 10:00:00']);
        $this->assertNull($read('30d')[$label]['previous']);
        $this->assertStringNotContainsString('previous', $read('30d')[$label]['hint']);

        // The same in the file.
        $space->updateAttributes(['created_at' => '2025-01-01 10:00:00']);
        $file = (new Exporter())->exportSpace($space, '30d', Exporter::FORMAT_XLSX, $now);
        $book = IOFactory::load($file['path']);
        unlink($file['path']);
        $this->assertMatchesRegularExpression('/^community-insights-space-[a-z0-9-]+-30d-2026-02-20_\d\d-\d\d-\d\d\.xlsx$/', $file['name']);
        $this->assertSame(['Summary', 'Data', 'Notes'], $book->getSheetNames());
        $rows = array_column($book->getSheetByName('Summary')->toArray(null, true, false), null, 0);
        $this->assertSame([$label, 2, 3], $rows[$label]);
        $data = $book->getSheetByName('Data')->toArray(null, true, false);
        $this->assertCount(31, $data);
        $column = array_search('Content, comments and likes: ' . $label, $data[0], true);
        $this->assertNotFalse($column, json_encode($data[0]));
        $this->assertSame(2, array_sum(array_column(array_slice($data, 1), $column)));
        $this->assertStringNotContainsString('Rebuilt', json_encode($data[0]));
        $this->assertStringContainsString($space->name, json_encode($book->getSheetByName('Notes')->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $file = (new Exporter())->exportSpace($space, '30d', Exporter::FORMAT_CSV, $now);
        $this->assertCount(31, array_filter(explode("\r\n", file_get_contents($file['path']))));
        unlink($file['path']);
        // A name without any letter that can be written in one.
        $space->name = '!!!';
        $file = (new Exporter())->exportSpace($space, '30d', Exporter::FORMAT_CSV, $now);
        unlink($file['path']);
        $this->assertStringStartsWith('community-insights-space-' . $space->id . '-30d-', $file['name']);
    }

    public function testTheMembersLineSaysWhatItIsAndMatchesACountPerPeriod(): void
    {
        // Members joined over two years, a few without a join date, some
        // gone (not members any more): the running sum of the chart must be,
        // at the end of each period, the count of the current members who
        // joined until then, for every period length.
        $space = Space::findOne(1);
        $rows = (new Query())->select(['space_id', 'user_id'])->from('space_membership')->where(['space_id' => $space->id])->all();
        mt_srand(11);
        foreach ($rows as $i => $row) {
            $date = $i % 5 === 0 ? null : date('Y-m-d H:i:s', strtotime('2024-03-01') + mt_rand(0, 720) * 86400);
            Yii::$app->db->createCommand()->update('space_membership', ['created_at' => $date], $row)->execute();
        }
        foreach (['30d', '90d', '1y', 'all'] as $range) {
            $series = new Series($range, strtotime(self::NOW));
            $report = (new SpaceStats($series))->report($space);
            $chart = array_column($report['charts'], null, 'id')['space-members'];
            $this->assertNotSame(Yii::t('CommunityInsightsModule.base', 'Members'), $chart['title'], 'The chart is not called simply "Members"');
            $this->assertNotEmpty($chart['note']);
            $values = $chart['series'][0]['values'];
            foreach ($series->buckets() as $b => $bucket) {
                if ($bucket['start'] > $series->lastComplete) {
                    $this->assertNull($values[$b]);
                    continue;
                }
                $end = min($bucket['end'], $series->lastComplete);
                $expected = (int)(new Query())->from('space_membership')
                    ->where(['space_id' => $space->id, 'status' => 3])
                    ->andWhere(['or', ['created_at' => null], ['<', 'created_at', date('Y-m-d', strtotime($end . ' +1 day'))]])
                    ->count();
                $this->assertSame($expected, $values[$b], "$range, period ending $end");
            }
            $known = array_values(array_filter($values, 'is_int'));
            $sorted = $known;
            sort($sorted);
            $this->assertSame($sorted, $known, "$range: the line of the current members never goes down");
        }
    }

    public function testTheRankingIsKeptForAFewMinutes(): void
    {
        if (Yii::$app->cache instanceof \yii\caching\DummyCache) {
            $this->markTestSkipped('The test application has no cache.');
        }
        Yii::$app->cache->flush();
        // Published content of a space: it changes the ranking.
        $content = (int)(new Query())->select('c.id')->from(['c' => 'content'])
            ->innerJoin(['s' => 'space'], 's.contentcontainer_id = c.contentcontainer_id')
            ->where(['c.state' => Content::STATE_PUBLISHED, 's.status' => Space::STATUS_ENABLED])->scalar();
        $this->assertGreaterThan(0, $content);
        $series = new Series('30d', strtotime(self::NOW));

        $this->module()->spaceRankingCacheSeconds = 300;
        $first = (new SpaceStats($series))->ranking(true);
        Yii::$app->db->createCommand()->update('content', ['created_at' => '2026-02-10 10:00:00'], ['id' => $content])->execute();
        $this->assertSame($first, (new SpaceStats($series))->ranking(true), 'Read from the cache');

        $this->module()->spaceRankingCacheSeconds = 0;
        $this->assertNotSame($first, (new SpaceStats($series))->ranking(true), 'Read again without the cache');
        Yii::$app->cache->flush();
    }

    public function testPrivateSpacesAreListedOnlyForWhoCanSeeThem(): void
    {
        // The fixtures have one private space; User2 is not a member.
        $hidden = Space::findOne(['visibility' => Space::VISIBILITY_NONE]);
        $this->assertNotNull($hidden);
        Yii::$app->db->createCommand()->delete('space_membership', ['space_id' => $hidden->id, 'user_id' => 3])->execute();
        $every = (int)Space::find()->where(['status' => [Space::STATUS_ENABLED, Space::STATUS_ARCHIVED]])->count();
        $series = new Series('30d', strtotime(self::NOW));
        $names = static fn(array $ranking) => array_map(static fn(array $row) => $row[0], $ranking['rows']);

        // The cache is shared by all the users: the administrator fills it.
        foreach ([300, 0] as $seconds) {
            $this->module()->spaceRankingCacheSeconds = $seconds;
            Yii::$app->cache->flush();
            self::becomeUser('Admin');
            $ranking = (new SpaceStats($series))->ranking();
            $this->assertContains($hidden->name, $names($ranking));
            $this->assertSame($every, $ranking['total']);

            self::becomeUser('User2');
            self::setGroupPermission(3, SeeAdminInformation::class);
            $ranking = (new SpaceStats($series))->ranking();
            $this->assertNotContains($hidden->name, $names($ranking), "Cache of $seconds seconds");
            $this->assertStringNotContainsString($hidden->guid, implode(' ', $ranking['links']));
            $this->assertNotEmpty($ranking['rows']);
            $this->assertSame(count($ranking['rows']), count($ranking['links']));
            // Not even their number.
            $this->assertSame($every - 1, $ranking['total']);
        }

        // The page and the export of every tab use the same list.
        $tables = array_column((new Report('30d', $this->module()))->tab(Report::TAB_SPACES)['tables'], null, 'id');
        $this->assertNotContains($hidden->name, array_column($tables['spaces-activity']['rows'], 0));
        $this->assertNotContains($hidden->name, $this->exported(false));
        $this->assertContains($hidden->name, $this->exported(true), 'The console exports every space');

        // A member of the private space sees it.
        Yii::$app->db->createCommand()->insert('space_membership', ['space_id' => $hidden->id, 'user_id' => 3, 'status' => 3, 'group_id' => 'member'])->execute();
        $this->assertContains($hidden->name, $names((new SpaceStats($series))->ranking()));

        // Nobody signed in: no private space.
        self::logout();
        $this->assertNotContains($hidden->name, $names((new SpaceStats($series))->ranking()));
    }

    /**
     * Every text in the workbook of all the tabs.
     *
     * @return string[]
     */
    private function exported(bool $allSpaces): array
    {
        $file = (new Exporter($this->module()))->export('all', '30d', Exporter::FORMAT_XLSX, null, $allSpaces);
        $texts = [];
        foreach ((new Xlsx())->load($file['path'])->getAllSheets() as $sheet) {
            $rows = $sheet->toArray();
            array_walk_recursive($rows, static function ($value) use (&$texts) {
                $texts[] = (string)$value;
            });
        }
        unlink($file['path']);

        return $texts;
    }

    public function testTheSpacesTabListsTheSpacesWithLinks(): void
    {
        $data = (new Report('30d', $this->module(), strtotime(self::NOW)))->tab(Report::TAB_SPACES);
        $tables = array_column($data['tables'], null, 'id');
        $this->assertArrayHasKey('spaces-activity', $tables);
        $this->assertCount(count($tables['spaces-activity']['rows']), $tables['spaces-activity']['links']);
    }

    public function testSpacesToFollow(): void
    {
        // Today is 2026-02-20: the last 30 days start on January 21, the 30 before on December 22.
        $silent = $this->space('Silent', '2025-01-01', ['2026-01-20 23:00:00' => 12]);
        $this->space('Wrote on the first day', '2025-01-01', ['2026-01-21 00:00:00' => 1]);
        $this->space('Woke up today', '2025-01-01', ['2025-06-01 10:00:00' => 1, '2026-02-20 08:00:00' => 1]);
        $this->space('Halved', '2025-01-01', ['2026-01-10 10:00:00' => 20, '2026-02-10 10:00:00' => 10]);
        $this->space('Almost halved', '2025-01-01', ['2026-01-10 10:00:00' => 20, '2026-02-10 10:00:00' => 11]);
        $this->space('Too few before', '2025-01-01', ['2026-01-10 10:00:00' => 9, '2026-02-10 10:00:00' => 1]);
        $this->space('Never', '2025-01-01', []);
        $this->space('Drafts only', null, ['2026-02-10 10:00:00' => 3], Content::STATE_DRAFT);
        $this->space('New', '2026-02-01', []);
        $this->space('Archived', '2025-01-01', [], Content::STATE_PUBLISHED, Space::STATUS_ARCHIVED);
        // Comments and likes are activity, but not content.
        $content = (int)(new Query())->select('MIN(id)')->from('content')->where(['contentcontainer_id' => $silent->contentcontainer_id])->scalar();
        Yii::$app->db->createCommand()->insert('comment', ['content_id' => $content, 'message' => 'x', 'created_at' => '2026-02-11 10:00:00', 'created_by' => 2])->execute();

        $list = (new SpaceStats(new Series('1y', strtotime(self::NOW))))->toFollow(true);
        $rows = array_column($list['rows'], null, 0);
        // The spaces of the fixtures have only content of 2020.
        $mine = array_values(array_filter(array_keys($rows), static fn($name) => in_array($name, ['Silent', 'Wrote on the first day', 'Woke up today', 'Halved',
            'Almost halved', 'Too few before', 'Never', 'Drafts only', 'New', 'Archived'], true)));

        // The ones that lost most first: 11, then 10, then nothing.
        $this->assertSame(['Silent', 'Halved', 'Drafts only', 'Never'], $mine);
        $this->assertSame(['Silent', SpaceStats::FOLLOW_SILENT, '2026-01-20', 0, 1, 12], $rows['Silent']);
        $this->assertSame(['Halved', SpaceStats::FOLLOW_DECLINING, '2026-02-10', 0, 10, 20], $rows['Halved']);
        $this->assertSame(['Never', SpaceStats::FOLLOW_NEVER, null, 0, 0, 0], $rows['Never']);
        $this->assertSame(count($list['rows']), $list['total']);
        $this->assertStringContainsString($silent->guid, $list['links'][0]);

        // The same whatever the period, and in the tab.
        $this->assertSame($list, (new SpaceStats(new Series('30d', strtotime(self::NOW))))->toFollow(true));
        $table = array_column((new Report('30d', $this->module(), strtotime(self::NOW), true))->tab(Report::TAB_SPACES)['tables'], null, 'id')['spaces-follow'];
        $this->assertSame('No content for 30 days', $table['rows'][0][1]);
        $this->assertCount(count($table['rows']), $table['links']);
    }

    public function testPrivateSpacesToFollowAreListedOnlyForWhoCanSeeThem(): void
    {
        $hidden = $this->space('Hidden and silent', '2025-01-01', []);
        $hidden->updateAttributes(['visibility' => Space::VISIBILITY_NONE]);
        $series = new Series('30d', strtotime(self::NOW));
        foreach ([300, 0] as $seconds) {
            $this->module()->spaceRankingCacheSeconds = $seconds;
            Yii::$app->cache->flush();
            // Not a member: "Manage spaces" (administrators have it) is enough.
            self::becomeUser('Admin');
            $this->assertContains($hidden->name, array_column((new SpaceStats($series))->toFollow()['rows'], 0));
            $this->assertContains($hidden->name, array_column((new SpaceStats($series))->ranking()['rows'], 0));

            self::becomeUser('User2');
            $list = (new SpaceStats($series))->toFollow();
            $this->assertNotContains($hidden->name, array_column($list['rows'], 0), "Cache of $seconds seconds");
            $this->assertStringNotContainsString($hidden->guid, implode(' ', $list['links']));
        }
        Yii::$app->cache->flush();
    }

    public function testTheExportOfTheSpacesToFollowHasDatesAndSaysWhenThereAreNone(): void
    {
        $read = function (): array {
            $file = (new Exporter($this->module()))->export(Report::TAB_SPACES, '30d', Exporter::FORMAT_XLSX, strtotime(self::NOW), true);
            $sheet = (new Xlsx())->load($file['path'])->getSheetByName('Spaces to follow');
            unlink($file['path']);
            $this->assertNotNull($sheet);

            return [$sheet->getCell('A3')->getValue(), $sheet->getCell('C3')->getFormattedValue(), \PhpOffice\PhpSpreadsheet\Shared\Date::isDateTime($sheet->getCell('C3'))];
        };
        $this->space('Silent', '2025-01-01', ['2026-01-10 10:00:00' => 12]);
        $this->assertSame(['Silent', '2026-01-10', true], $read());

        Yii::$app->db->createCommand()->update('space', ['status' => Space::STATUS_ARCHIVED])->execute();
        $this->assertStringStartsWith('No space to follow', $read()[0]);
    }

    /**
     * A space with content created at the times given (time => how many).
     *
     * @param array<string, int> $content
     */
    private function space(string $name, ?string $createdAt, array $content, int $state = Content::STATE_PUBLISHED, int $status = Space::STATUS_ENABLED): Space
    {
        static $record = 900000;
        $db = Yii::$app->db;
        $guid = 'follow-' . md5($name . mt_rand());
        $db->createCommand()->insert('space', ['guid' => $guid, 'name' => $name, 'status' => $status,
            'visibility' => Space::VISIBILITY_ALL, 'join_policy' => 1, 'created_at' => $createdAt])->execute();
        $id = (int)$db->getLastInsertID();
        $db->createCommand()->insert('contentcontainer', ['guid' => $guid, 'class' => Space::class, 'pk' => $id, 'owner_user_id' => 1])->execute();
        $container = (int)$db->getLastInsertID();
        $db->createCommand()->update('space', ['contentcontainer_id' => $container], ['id' => $id])->execute();
        foreach ($content as $at => $n) {
            for ($i = 0; $i < $n; $i++) {
                $db->createCommand()->insert('content', ['guid' => 'follow-' . (++$record) . mt_rand(), 'object_model' => \humhub\modules\post\models\Post::class,
                    'object_id' => $record, 'visibility' => 1, 'state' => $state, 'contentcontainer_id' => $container,
                    'created_at' => $at, 'created_by' => 1])->execute();
            }
        }

        return Space::findOne($id);
    }

    public function testTheStatisticsOfASpaceAreForItsAdministratorsByDefault(): void
    {
        $permission = new ViewSpaceInsights();
        $this->assertTrue($permission->getDefaultState(Space::USERGROUP_ADMIN) === ViewSpaceInsights::STATE_ALLOW);
        $this->assertTrue($permission->getDefaultState(Space::USERGROUP_OWNER) === ViewSpaceInsights::STATE_ALLOW);
        $this->assertTrue($permission->getDefaultState(Space::USERGROUP_MEMBER) === ViewSpaceInsights::STATE_DENY);
        $this->assertFalse($permission->canChangeState(Space::USERGROUP_GUEST));
        $this->assertSame([], $this->module()->getPermissions());
        $this->assertCount(1, $this->module()->getPermissions(Space::findOne(1)));
    }
}
