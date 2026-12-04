<?php

/*
 * This file is part of fof/byobu.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Byobu\Listeners;

use Flarum\Post\Event\Saving;
use FoF\Byobu\Concerns\ExtensionsDiscovery;
use FoF\Byobu\Discussion\Screener;
use FoF\Byobu\Migration\Freeze;

class IgnoreApprovals
{
    use ExtensionsDiscovery;

    public function __construct(protected Freeze $freeze)
    {
    }

    public function handle(Saving $event): void
    {
        // Saving a post approves it here without asking the gate, where the freeze denies approving.
        if ($this->freeze->active()) {
            return;
        }

        /** @var Screener $screener */
        $screener = resolve('byobu.screener');
        $screener = $screener->fromDiscussion($event->post->discussion);

        if ($this->extensionIsEnabled('flarum-approval') && $screener->isPrivate()) {
            /** @phpstan-ignore-next-line */
            $event->post->is_approved = true;
        }
    }
}
