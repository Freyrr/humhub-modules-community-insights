<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\communityInsights\Module;
use Yii;

/**
 * Keeps for a few minutes what is read live from the tables of HumHub with
 * heavy queries (activity by space, spaces to follow, answers to the
 * content), so that opening a tab again costs nothing. A cache that does not
 * work is logged and never stops the page.
 *
 * It is shared by all the users: what depends on who asks is filtered after.
 */
class ReadCache
{
    /**
     * Seconds the values are kept (Module::$spaceRankingCacheSeconds); 0: read every time.
     */
    public static function seconds(): int
    {
        $module = Yii::$app->getModule('community-insights');

        return $module instanceof Module ? max(0, $module->spaceRankingCacheSeconds) : 0;
    }

    /**
     * @param array<int, string|int> $key
     * @param callable(): array $read
     */
    public static function get(array $key, callable $read): array
    {
        $seconds = self::seconds();
        if ($seconds <= 0) {
            return $read();
        }
        try {
            $cached = Yii::$app->cache->get($key);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (\Throwable $e) {
            Yii::error($e, 'community-insights');
        }
        $values = $read();
        try {
            Yii::$app->cache->set($key, $values, $seconds);
        } catch (\Throwable $e) {
            Yii::error($e, 'community-insights');
        }

        return $values;
    }
}
