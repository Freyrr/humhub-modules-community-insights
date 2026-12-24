<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\communityInsights\services\Metrics;
use humhub\modules\communityInsights\services\Signals;

/**
 * The traffic lights: red, yellow and green readings of the figures.
 */
class SignalsTest extends InsightsTestCase
{
    public function testNothingWrittenInAWeekIsRed(): void
    {
        // Content two weeks ago, silence since.
        $this->value(self::day(-14), Metrics::CONTENT_NEW, 5);

        $signals = (new Signals())->compute();

        $this->assertHasLevel(Signals::RED, $signals);
    }

    public function testHighConcentrationIsRed(): void
    {
        $this->value(self::day(-1), Metrics::AUTHORS_CONCENTRATION, 80);
        $this->value(self::day(-1), Metrics::AUTHORS_MONTH, 40);
        // Content present, so that the silence rule does not dominate.
        $this->value(self::day(-1), Metrics::CONTENT_NEW, 3);

        $signals = (new Signals())->compute();

        $this->assertHasLevel(Signals::RED, $signals);
    }

    public function testConcentrationOfASmallCommunityIsNoSignal(): void
    {
        // 8 authors: the top 10 write everything by definition.
        $this->value(self::day(-1), Metrics::AUTHORS_CONCENTRATION, 100);
        $this->value(self::day(-1), Metrics::AUTHORS_MONTH, 8);
        $this->value(self::day(-1), Metrics::CONTENT_NEW, 3);

        $this->assertSame([], (new Signals())->compute());
    }

    public function testDecliningActiveUsersAreYellow(): void
    {
        // Monthly active users declining steadily over 90 days: from 100 to 80.
        for ($i = 89; $i >= 1; $i--) {
            $this->value(self::day(-$i), Metrics::ACTIVE_MONTH, 100 - intdiv(89 - $i, 2));
        }
        $this->value(self::day(-1), Metrics::CONTENT_NEW, 2);

        $signals = (new Signals())->compute();

        $this->assertHasLevel(Signals::YELLOW, $signals);
    }

    public function testReactivationsAreGreen(): void
    {
        $this->value(self::day(-5), Metrics::USERS_REACTIVATED, 3);
        $this->value(self::day(-1), Metrics::CONTENT_NEW, 2);

        $signals = (new Signals())->compute();

        $this->assertHasLevel(Signals::GREEN, $signals);
    }

    public function testOneOrTwoUsersAreNoGoodNews(): void
    {
        $this->value(self::day(-5), Metrics::USERS_REACTIVATED, 2);
        $this->value(self::day(-1), Metrics::CONTENT_NEW, 2);
        // From 4 to 5 is +25%, and one user.
        for ($i = 80; $i > 0; $i--) {
            $this->value(self::day(-$i), Metrics::ACTIVE_MONTH, $i > 20 ? 4 : 5);
        }

        $this->assertNotContains(Signals::GREEN, array_column((new Signals())->compute(), 'level'));
    }

    public function testSilenceIsNotToldWhenTheDailyRunIsLate(): void
    {
        $this->value(self::day(-20), Metrics::CONTENT_NEW, 4);
        $this->module()->settings->set('firstDay', self::day(-60));
        $this->module()->settings->set('lastCompletedDay', self::day(-6));
        $this->assertSame([], (new Signals())->compute());

        // Yesterday not counted yet, as every morning: the 7 days before it are enough.
        $this->module()->settings->set('lastCompletedDay', self::day(-2));
        $this->assertHasLevel(Signals::RED, (new Signals())->compute());
    }

    public function testNoFiguresGiveNoGuesses(): void
    {
        $signals = (new Signals())->compute();

        $this->assertSame([], $signals);
    }

    /**
     * @param array<int, array{level: string, text: string}> $signals
     */
    private function assertHasLevel(string $level, array $signals): void
    {
        $levels = array_column($signals, 'level');
        $this->assertContains($level, $levels);
    }
}
