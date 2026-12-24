<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\content\models\Content;
use humhub\modules\space\models\Space;
use Yii;
use yii\db\Expression;
use yii\db\Query;

/**
 * The content to look at: what the community answered most, and what nobody
 * answered yet, with a link to it.
 *
 * Each user gets only the content they can open in HumHub. The author is
 * never shown. The lists are for the page: they are not exported.
 */
class ContentLists
{
    /** Rows shown of each list. */
    public const MAX_ROWS = 10;
    /** Content read to find them: who asks may not see all of it. */
    private const CANDIDATES = 100;

    public function __construct(private readonly Series $series)
    {
    }

    /**
     * Published in the period, most comments and likes of other users first.
     *
     * @return array{rows: array<int, array>, links: array<int, string>} rows: title, space, day, comments, likes
     */
    public function mostAnswered(): array
    {
        $answers = (new Query())
            ->select(['content_id', 'comments' => 'SUM(comments)', 'likes' => 'SUM(likes)'])
            ->from(['t' => $this->answers('comment', 1, 0)->union($this->answers('like', 0, 1), true)])
            ->groupBy('content_id');
        $rows = $this->content()
            ->select(['c.id', 'a.comments', 'a.likes'])
            ->innerJoin(['a' => $answers], 'a.content_id = c.id')
            ->orderBy(new Expression('a.comments + a.likes DESC, a.comments DESC, c.id DESC'))
            ->limit(self::CANDIDATES)
            ->all();

        return $this->listed($rows, true);
    }

    /**
     * Published in the period and at least a day ago, without any comment or
     * like of another user until now: the most recent first.
     *
     * @return array{rows: array<int, array>, links: array<int, string>} rows: title, space, day
     */
    public function unanswered(): array
    {
        $none = static fn(string $table) => ['not exists', self::others((new Query())->select(new Expression('1'))->from(['x' => $table])
            ->where('x.content_id = c.id'), $table)];
        $rows = $this->content()
            ->select(['c.id'])
            ->andWhere($none('comment'))
            ->andWhere($none('like'))
            ->orderBy(['c.created_at' => SORT_DESC, 'c.id' => SORT_DESC])
            ->limit(self::CANDIDATES)
            ->all();

        return $this->listed($rows, false);
    }

    /**
     * Published on the days of the period that have ended.
     */
    private function content(): Query
    {
        return (new Query())
            ->from(['c' => 'content'])
            ->where(['c.state' => Content::STATE_PUBLISHED])
            // Content::canView() lets everybody see the public content of a
            // private space, but its page and the name of the space are not for them.
            ->andWhere(['or', ['c.contentcontainer_id' => null], ['not in', 'c.contentcontainer_id', SpaceStats::closed('contentcontainer_id')->andWhere(['IS NOT', 'contentcontainer_id', null])]])
            ->andWhere(['>=', 'c.created_at', $this->series->from])
            ->andWhere(['<', 'c.created_at', date('Y-m-d', strtotime($this->series->lastEnded . ' +1 day'))]);
    }

    private function answers(string $table, int $comments, int $likes): Query
    {
        $query = (new Query())
            ->select(['content_id' => 'c.id', 'comments' => new Expression((string)$comments), 'likes' => new Expression((string)$likes)])
            ->from(['x' => $table])
            ->innerJoin(['c' => 'content'], 'c.id = x.content_id')
            ->where(['>=', 'c.created_at', $this->series->from]);

        return self::others($query, $table);
    }

    /**
     * Not of the author of the content, and not a like on a comment.
     */
    private static function others(Query $query, string $table): Query
    {
        $query->andWhere('c.created_by IS NULL OR x.created_by <> c.created_by');

        return $table === 'like' ? $query->andWhere(['x.content_addon_record_id' => null]) : $query;
    }

    /**
     * @param array<int, array<string, mixed>> $candidates
     */
    private function listed(array $candidates, bool $counts): array
    {
        $result = ['rows' => [], 'links' => []];
        if (Yii::$app->user->isGuest) {
            return $result;
        }
        $contents = Content::find()->where(['id' => array_column($candidates, 'id')])->indexBy('id')->all();
        foreach ($candidates as $candidate) {
            if (count($result['rows']) === self::MAX_ROWS) {
                break;
            }
            // A content whose module is broken or gone does not stop the list.
            try {
                $content = $contents[$candidate['id']] ?? null;
                if ($content === null || $content->getModel() === null || !$content->canView()) {
                    continue;
                }
                $title = trim((string)preg_replace('/\s+/u', ' ', strip_tags((string)$content->getContentDescription())));
                $container = $content->getContainer();
                $row = [
                    $title === '' ? $content->getContentName() : mb_strimwidth($title, 0, 80, '…'),
                    // The name of a profile is the one of a person.
                    $container instanceof Space ? $container->name : Yii::t('CommunityInsightsModule.base', 'Outside the spaces'),
                    substr((string)$content->created_at, 0, 10),
                ];
                $url = $content->getUrl();
            } catch (\Throwable $e) {
                Yii::warning($e, 'community-insights');
                continue;
            }
            $result['rows'][] = $counts ? [...$row, (int)$candidate['comments'], (int)$candidate['likes']] : $row;
            $result['links'][] = $url;
        }

        return $result;
    }
}
