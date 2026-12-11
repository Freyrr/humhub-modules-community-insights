<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\functional;

use communityInsights\FunctionalTester;
use humhub\modules\space\models\Space;

/**
 * The statistics of a space: its administrators and the administration
 * see them, the other members do not.
 */
class SpaceAccessCest
{
    public function testSpaceAdministratorsSeeTheStatistics(FunctionalTester $I): void
    {
        // User1 is administrator of space 4.
        $I->amUser1();
        $I->amOnRoute('/community-insights/space/index', ['cguid' => Space::findOne(4)->guid, 'range' => '90d']);
        $I->seeResponseCodeIs(200);
        $I->see('of the space');
        $I->see('New members');
    }

    public function testMembersDoNotSeeTheStatistics(FunctionalTester $I): void
    {
        // User1 is a plain member of space 3.
        $I->amUser1();
        $I->amOnRoute('/community-insights/space/index', ['cguid' => Space::findOne(3)->guid]);
        $I->seeResponseCodeIs(403);
    }

    public function testTheAdministrationSeesEverySpace(FunctionalTester $I): void
    {
        $I->amAdmin();
        $I->amOnRoute('/community-insights/space/index', ['cguid' => Space::findOne(2)->guid]);
        $I->seeResponseCodeIs(200);
        $I->amOnRoute('/community-insights/admin', ['tab' => 'spaces']);
        $I->see('Activity by space');
    }
}
