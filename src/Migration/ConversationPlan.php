<?php

/*
 * This file is part of fof/byobu.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Byobu\Migration;

class ConversationPlan
{
    /**
     * @param array<string, mixed>                                                                                              $dialog
     * @param list<array{post_id: int, post_number: int, row: array<string, mixed>}>                                               $messages In order.
     * @param array<int, array{is_recipient: bool, joined_at: mixed, read_number: int, last_read_at: mixed}>                     $members  By user ID.
     * @param list<int>                                                                                                          $groups
     * @param array<string, int>                                                                                                 $dropped  Posts left behind, by type.
     */
    public function __construct(
        public int $discussionId,
        public array $dialog,
        public array $messages,
        public array $members,
        public array $groups,
        public array $dropped,
        public int $unapproved,
        public int $hidden,
        public int $restricted,
        public int $rewrittenReplies,
        public bool $tooLong,
        public string $fingerprint,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->messages === [];
    }
}
