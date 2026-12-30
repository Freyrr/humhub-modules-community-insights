<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\communityInsights\models\ActiveDay;
use humhub\modules\communityInsights\services\Engagement;
use humhub\modules\communityInsights\services\Metrics;
use humhub\modules\content\models\Content;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use Yii;

/**
 * The engagement figures: authors, concentration, spaces alive,
 * reactivations and cohorts. The dates are in 2030, far from every
 * fixture.
 */
class EngagementTest extends InsightsTestCase
{
    public function testAuthorsPerDayWeekAndMonth(): void
    {
        // Two authors on the 10th (one of them twice), one on the 15th.
        $this->post('2030-01-10 10:00:00', 2);
        $this->post('2030-01-10 11:00:00', 3);
        $this->post('2030-01-15 10:00:00', 3);

        $values = (new Engagement())->compute('2030-01-01', '2030-01-31');

        $this->assertSame(2, $values['2030-01-10'][Metrics::AUTHORS_DAY]['']);
        $this->assertSame(1, $values['2030-01-15'][Metrics::AUTHORS_DAY]['']);
        // The window of the 15th reaches the 10th and counts both authors once.
        $this->assertSame(2, $values['2030-01-15'][Metrics::AUTHORS_WEEK]['']);
        $this->assertSame(2, $values['2030-01-15'][Metrics::AUTHORS_MONTH]['']);
        // Before the first post the authors are zero, written: a zero is a
        // fact, not a missing value (the average would skip the day otherwise).
        $this->assertSame(0, $values['2030-01-05'][Metrics::AUTHORS_DAY]['']);
        $this->assertSame(0, $values['2030-01-05'][Metrics::AUTHORS_WEEK]['']);
    }

    public function testOnlyPublishedContentMakesAuthors(): void
    {
        // A deleted and a draft post on the 10th: neither makes its writer an
        // author, like the flows count only published content.
        $deleted = $this->post('2030-01-10 10:00:00', 2);
        Content::updateAll(['state' => Content::STATE_DELETED], ['id' => $deleted->content->id]);
        $draft = $this->post('2030-01-10 11:00:00', 3);
        Content::updateAll(['state' => Content::STATE_DRAFT], ['id' => $draft->content->id]);
        // A published one instead does.
        $this->post('2030-01-10 12:00:00', 4);

        $values = (new Engagement())->compute('2030-01-10', '2030-01-10');

        $this->assertSame(1, $values['2030-01-10'][Metrics::AUTHORS_DAY]['']);
    }

    public function testCommentsAndLikesMakeAuthors(): void
    {
        $post = $this->post('2030-01-10 10:00:00', 2);
        Yii::$app->db->createCommand()->insert('comment', [
            'content_id' => $post->content->id,
            'message' => 'test',
            'created_by' => 4,
            'created_at' => '2030-01-10 12:00:00',
        ])->execute();
        Yii::$app->db->createCommand()->insert('like', [
            'content_id' => $post->content->id,
            'created_by' => 5,
            'created_at' => '2030-01-10 13:00:00',
        ])->execute();

        $values = (new Engagement())->compute('2030-01-10', '2030-01-10');

        $this->assertSame(3, $values['2030-01-10'][Metrics::AUTHORS_DAY]['']);
    }

    public function testConcentrationOfTheTopAuthors(): void
    {
        // User 2 writes 7 posts, user 3 writes 3: with only two authors the
        // top 10 are everyone and the share is 100.
        for ($i = 0; $i < 7; $i++) {
            $this->post('2030-01-10 10:0' . $i . ':00', 2);
        }
        for ($i = 0; $i < 3; $i++) {
            $this->post('2030-01-11 10:0' . $i . ':00', 3);
        }

        $values = (new Engagement())->compute('2030-01-20', '2030-01-20');

        $this->assertSame(100, $values['2030-01-20'][Metrics::AUTHORS_CONCENTRATION]['']);
    }

    public function testSpacesAliveInTheWindow(): void
    {
        $this->post('2030-01-10 10:00:00', 2);

        $values = (new Engagement())->compute('2030-01-10', '2030-01-20');

        $this->assertSame(1, $values['2030-01-10'][Metrics::SPACES_ACTIVE]['']);
        // Still alive 20 days later (the window is 30 days).
        $this->assertSame(1, $values['2030-01-20'][Metrics::SPACES_ACTIVE]['']);
    }

    public function testReactivationsNeedASilenceOfThirtyDays(): void
    {
        $this->activeDay(2, '2030-01-01');
        $this->activeDay(2, '2030-02-15'); // back after 45 days: reactivated
        $this->activeDay(3, '2030-02-10');
        $this->activeDay(3, '2030-02-15'); // back after 5 days: not
        $this->activeDay(4, '2030-02-15'); // never seen before: not

        $this->assertSame(1, (new Engagement())->reactivations('2030-02-15'));
    }

    public function testCohortsGiveSizeAndActiveShare(): void
    {
        $cohorts = (new Engagement())->cohorts(date('Y-m-d'));

        $this->assertNotEmpty($cohorts);
        foreach ($cohorts as $cohort => $row) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}$/', $cohort);
            $this->assertGreaterThan(0, $row['size']);
            $this->assertGreaterThanOrEqual(0, $row['active']);
            $this->assertLessThanOrEqual(100, $row['active']);
        }
    }

    public function testADeletedUserIsNotAmongTheActiveOnesOfACohort(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->update('user', ['created_at' => '2029-01-01 00:00:00', 'status' => User::STATUS_ENABLED])->execute();
        $db->createCommand()->update('user', ['created_at' => '2030-01-02 00:00:00'], ['id' => [2, 3, 4]])->execute();
        foreach ([2, 3] as $user) {
            $this->activeDay($user, '2030-01-20');
        }
        $this->assertSame(['size' => 3, 'active' => 67], (new Engagement())->cohorts('2030-01-31')['2030-01']);

        $db->createCommand()->update('user', ['status' => User::STATUS_SOFT_DELETED], ['id' => 3])->execute();
        $this->assertSame(['size' => 2, 'active' => 50], (new Engagement())->cohorts('2030-01-31')['2030-01']);
    }

    private function post(string $createdAt, int $userId): Post
    {
        $user = User::findOne(['id' => $userId]);
        $this->assertNotNull($user);
        Yii::$app->user->setIdentity($user);
        $post = new Post(Space::findOne(['id' => 2]), ['message' => 'Engagement test']);
        $this->assertTrue($post->save());
        Content::updateAll(['created_at' => $createdAt, 'created_by' => $userId], ['id' => $post->content->id]);

        return $post;
    }

    private function activeDay(int $userId, string $day): void
    {
        Yii::$app->db->createCommand()->insert(ActiveDay::tableName(), [
            'user_id' => $userId,
            'day' => $day,
        ])->execute();
    }
}
