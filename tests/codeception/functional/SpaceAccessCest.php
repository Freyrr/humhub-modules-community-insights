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

    public function testTheAdministrationHasThemUnderTheStream(FunctionalTester $I): void
    {
        $entry = '#space-main-menu a[href*="community-insights%2Fspace"]';
        $I->amAdmin();
        $I->amOnSpace(Space::findOne(4)->guid);
        $I->seeElement($entry);
        $I->click($entry);
        $I->seeResponseCodeIs(200);
        $I->see('of the space');
        $I->seeElement($entry . '.active');
    }

    public function testTheOthersDoNotHaveThemUnderTheStream(FunctionalTester $I): void
    {
        // User1 is administrator of space 4: the gear icon only.
        $I->amUser1();
        $I->amOnSpace(Space::findOne(4)->guid);
        $I->seeElement('#space-main-menu');
        $I->dontSeeElement('#space-main-menu a[href*="community-insights%2Fspace"]');
        $I->seeElement('a[href*="community-insights%2Fspace"]');
    }

    public function testMembersDoNotSeeTheStatistics(FunctionalTester $I): void
    {
        // User1 is a plain member of space 3.
        $I->amUser1();
        $I->amOnRoute('/community-insights/space/index', ['cguid' => Space::findOne(3)->guid]);
        $I->seeResponseCodeIs(403);
        foreach (['csv', 'xlsx'] as $format) {
            $I->amOnRoute('/community-insights/space/export', ['cguid' => Space::findOne(3)->guid, 'format' => $format]);
            $I->seeResponseCodeIs(403);
        }
    }

    public function testSpaceAdministratorsExportTheStatistics(FunctionalTester $I): void
    {
        $I->amUser1();
        $guid = Space::findOne(4)->guid;
        $I->amOnRoute('/community-insights/space/index', ['cguid' => $guid, 'range' => '90d']);
        $I->seeElement('a[href*="community-insights%2Fspace%2Fexport"][href*="range=90d"]');
        $I->amOnRoute('/community-insights/space/export', ['cguid' => $guid, 'range' => '90d', 'format' => 'csv']);
        $I->seeResponseCodeIs(200);
        $I->see('Period start');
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
