<?php

/*
 * This file is part of fof/byobu.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Byobu\Access;

use Flarum\User\Access\AbstractPolicy;
use Flarum\User\User;
use FoF\Byobu\Migration\Freeze;

class FrozenGlobalPolicy extends AbstractPolicy
{
    protected const ABILITIES = [
        'discussion.startPrivateDiscussionWithUsers',
        'discussion.startPrivateDiscussionWithGroups',
        'discussion.startPrivateDiscussionWithBlockers',
        'discussion.addMoreThanTwoUserRecipients',
        'discussion.editUserRecipients',
        'discussion.editGroupRecipients',
    ];

    public function __construct(protected Freeze $freeze)
    {
    }

    public function can(User $actor, string $ability): ?string
    {
        // Forced, so no other extension's policy can allow it back.
        return in_array($ability, self::ABILITIES, true) && $this->freeze->active() ? $this->forceDeny() : null;
    }
}
