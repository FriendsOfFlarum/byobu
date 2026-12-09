<?php

/*
 * This file is part of fof/byobu.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Byobu\Tests\integration\api;

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\Byobu\Migration\Freeze;
use PHPUnit\Framework\Attributes\Test;

class UnfrozenPrivateDiscussionsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    /** A reply to a private discussion loads each recipient it notifies. */
    protected function allowedRepeatedQueries(): array
    {
        return ['users`.`id` = ? limit ?', 'users"."id" = ? limit ?'];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-byobu');

        $this->prepareDatabase([
            User::class   => [$this->normalUser()],
            'discussions' => [
                ['id' => 1, 'title' => 'Private', 'slug' => 'private', 'comment_count' => 1, 'participant_count' => 1, 'created_at' => '2024-01-01 00:00:00', 'last_posted_at' => '2024-01-01 00:00:00', 'is_private' => 1, 'user_id' => 2, 'first_post_id' => 1, 'last_post_id' => 1, 'last_post_number' => 1],
            ],
            'posts' => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Private</p></t>', 'created_at' => '2024-01-01 00:00:00', 'is_private' => 0],
            ],
            'recipients' => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 1, 'group_id' => null, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00', 'removed_at' => null],
                ['id' => 2, 'discussion_id' => 1, 'user_id' => 2, 'group_id' => null, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00', 'removed_at' => null],
            ],
        ]);

        $this->setting(Freeze::SETTING, false);
    }

    #[Test]
    public function unfrozen_private_discussions_take_replies(): void
    {
        $response = $this->send($this->request('POST', '/api/posts', [
            'authenticatedAs' => 2,
            'json'            => ['data' => [
                'type'          => 'posts',
                'attributes'    => ['content' => 'A reply'],
                'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]],
            ]],
        ]));

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    }
}
