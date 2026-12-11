<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\communityInsights\permissions\ViewSpaceInsights;
use humhub\modules\communityInsights\services\Report;
use humhub\modules\communityInsights\services\Series;
use humhub\modules\communityInsights\services\SpaceStats;
use humhub\modules\content\models\Content;
use humhub\modules\space\models\Space;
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
        $ranking = $stats->ranking();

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
        // Members at the end of each day: the one who joined on the 5th is counted from then.
        $total = array_combine($byId['space-members']['keys'], $byId['space-members']['series'][0]['values']);
        $this->assertSame($members - 1, $total['2026-02-04']);
        $this->assertSame($members, $total['2026-02-05']);
        // Today has not ended.
        $this->assertNull($total['2026-02-20']);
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
        $first = (new SpaceStats($series))->ranking();
        Yii::$app->db->createCommand()->update('content', ['created_at' => '2026-02-10 10:00:00'], ['id' => $content])->execute();
        $this->assertSame($first, (new SpaceStats($series))->ranking(), 'Read from the cache');

        $this->module()->spaceRankingCacheSeconds = 0;
        $this->assertNotSame($first, (new SpaceStats($series))->ranking(), 'Read again without the cache');
        Yii::$app->cache->flush();
    }

    public function testTheSpacesTabListsTheSpacesWithLinks(): void
    {
        $data = (new Report('30d', $this->module(), strtotime(self::NOW)))->tab(Report::TAB_SPACES);
        $tables = array_column($data['tables'], null, 'id');
        $this->assertArrayHasKey('spaces-activity', $tables);
        $this->assertCount(count($tables['spaces-activity']['rows']), $tables['spaces-activity']['links']);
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
