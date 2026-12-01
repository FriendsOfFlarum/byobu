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

use Flarum\Discussion\Discussion;
use Flarum\User\Access\AbstractPolicy;
use Flarum\User\User;
use FoF\Byobu\Discussion\Screener;
use FoF\Byobu\Migration\Freeze;

class FrozenDiscussionPolicy extends AbstractPolicy
{
    /**
     * What changes a discussion or what it holds, from core, the bundled
     * extensions and Byōbu. Reading abilities are left alone.
     */
    public const ABILITIES = [
        'reply', 'rename', 'hide', 'delete', 'tag', 'sticky', 'lock', 'split', 'merge',
        'editUserRecipients', 'editGroupRecipients', 'transformToPublic', 'makePublic',
        'replyWithoutApproval', 'startWithoutApproval', 'approvePosts',
    ];

    public function __construct(protected Freeze $freeze, protected Screener $screener)
    {
    }

    public function can(User $actor, string $ability, Discussion $discussion): ?string
    {
        // Byōbu checks some as global permissions against the discussion.
        $ability = preg_replace('/^discussion\./', '', $ability);

        if (!in_array($ability, self::ABILITIES, true) || !$this->freeze->active()) {
            return null;
        }

        return $this->screener->isPrivateDiscussion($discussion) ? $this->forceDeny() : null;
    }
}
