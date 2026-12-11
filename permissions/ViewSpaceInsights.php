<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\permissions;

use humhub\libs\BasePermission;
use humhub\modules\space\models\Space;
use Yii;

/**
 * See the statistics of a space (members, content, comments, likes and
 * authors over time; aggregated figures only). By default the owner and the
 * administrators of the space; the other roles can be allowed in the
 * permissions of the space. Users who may see the information pages of the
 * administration see them for every space.
 */
class ViewSpaceInsights extends BasePermission
{
    /**
     * @inheritdoc
     */
    protected $moduleId = 'community-insights';

    /**
     * @inheritdoc
     */
    public $defaultAllowedGroups = [
        Space::USERGROUP_OWNER,
        Space::USERGROUP_ADMIN,
    ];

    /**
     * @inheritdoc
     */
    protected $fixedGroups = [
        Space::USERGROUP_OWNER,
        Space::USERGROUP_USER,
        Space::USERGROUP_GUEST,
    ];

    /**
     * @inheritdoc
     */
    public function getTitle()
    {
        return Yii::t('CommunityInsightsModule.base', 'See the statistics of the space');
    }

    /**
     * @inheritdoc
     */
    public function getDescription()
    {
        return Yii::t('CommunityInsightsModule.base', 'Members, content, comments, likes and authors of the space over time (aggregated figures only).');
    }
}
