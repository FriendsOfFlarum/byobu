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

use Flarum\Post\Post;
use Flarum\User\Access\AbstractPolicy;
use Flarum\User\User;
use FoF\Byobu\Discussion\Screener;
use FoF\Byobu\Migration\Freeze;

class FrozenPostPolicy extends AbstractPolicy
{
    /** Flagging stays open: moderators may still need to hear about a post. */
    public const ABILITIES = ['edit', 'hide', 'delete', 'approve', 'like', 'react', 'deleteReactions'];

    public function __construct(protected Freeze $freeze, protected Screener $screener)
    {
    }

    public function can(User $actor, string $ability, Post $post): ?string
    {
        if (!in_array($ability, self::ABILITIES, true) || !$this->freeze->active() || !$post->discussion) {
            return null;
        }

        return $this->screener->isPrivateDiscussion($post->discussion) ? $this->forceDeny() : null;
    }
}
