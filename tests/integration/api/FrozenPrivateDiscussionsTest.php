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

use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\Byobu\Migration\Freeze;
use PHPUnit\Framework\Attributes\Test;

class FrozenPrivateDiscussionsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-byobu');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'alice', 'email' => 'alice@example.com', 'password' => 'too-obscure', 'is_email_confirmed' => 1],
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'discussion.startPrivateDiscussionWithUsers'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'discussion.editUserRecipients'],
            ],
            'discussions' => [
                ...array_map(fn (int $id) => ['id' => $id, 'title' => "Private $id", 'slug' => "private-$id", 'comment_count' => 1, 'participant_count' => 1, 'created_at' => '2024-01-01 00:00:00', 'last_posted_at' => '2024-01-01 00:00:00', 'is_private' => 1, 'user_id' => 2, 'first_post_id' => $id, 'last_post_id' => $id, 'last_post_number' => 1], range(10, 16)),
                ['id' => 1, 'title' => 'Private', 'slug' => 'private', 'comment_count' => 1, 'participant_count' => 1, 'created_at' => '2024-01-01 00:00:00', 'last_posted_at' => '2024-01-01 00:00:00', 'is_private' => 1, 'user_id' => 2, 'first_post_id' => 1, 'last_post_id' => 1, 'last_post_number' => 1],
                ['id' => 2, 'title' => 'Public', 'slug' => 'public', 'comment_count' => 1, 'participant_count' => 1, 'created_at' => '2024-01-01 00:00:00', 'last_posted_at' => '2024-01-01 00:00:00', 'is_private' => 0, 'user_id' => 2, 'first_post_id' => 2, 'last_post_id' => 2, 'last_post_number' => 1],
            ],
            'posts' => [
                ...array_map(fn (int $id) => ['id' => $id, 'discussion_id' => $id, 'number' => 1, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>More</p></t>', 'created_at' => '2024-01-01 00:00:00', 'is_private' => 0], range(10, 16)),
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Private</p></t>', 'created_at' => '2024-01-01 00:00:00', 'is_private' => 0],
                ['id' => 2, 'discussion_id' => 2, 'number' => 1, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Public</p></t>', 'created_at' => '2024-01-01 00:00:00', 'is_private' => 0],
            ],
            'recipients' => [
                ...array_map(fn (int $id) => ['id' => 100 + $id, 'discussion_id' => $id, 'user_id' => 2, 'group_id' => null, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00', 'removed_at' => null], range(10, 16)),
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 1, 'group_id' => null, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00', 'removed_at' => null],
                ['id' => 2, 'discussion_id' => 1, 'user_id' => 2, 'group_id' => null, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00', 'removed_at' => null],
                ['id' => 3, 'discussion_id' => 1, 'user_id' => 3, 'group_id' => null, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00', 'removed_at' => null],
            ],
        ]);

        $this->setting(Freeze::SETTING, true);
    }

    #[Test]
    public function nobody_can_start_a_private_discussion(): void
    {
        $response = $this->send($this->request('POST', '/api/discussions', [
            'authenticatedAs' => 1,
            'json'            => ['data' => [
                'type'          => 'discussions',
                'attributes'    => ['title' => 'New', 'content' => 'Hello there'],
                'relationships' => ['recipientUsers' => ['data' => [['type' => 'users', 'id' => '2']]]],
            ]],
        ]));

        $this->assertSame(403, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(9, $this->database()->table('discussions')->count());
    }

    #[Test]
    public function the_forum_offers_no_private_discussions(): void
    {
        $response = $this->send($this->request('GET', '/api', ['authenticatedAs' => 1]));

        $attributes = json_decode((string) $response->getBody(), true)['data']['attributes'];

        $this->assertFalse($attributes['canStartPrivateDiscussion']);
        $this->assertFalse($attributes['canStartPrivateDiscussionWithUsers']);
        $this->assertTrue($attributes['byobuFrozen']);
    }

    #[Test]
    public function nobody_can_reply_to_a_private_discussion(): void
    {
        foreach ([1, 2] as $actorId) {
            $response = $this->send($this->request('POST', '/api/posts', [
                'authenticatedAs' => $actorId,
                'json'            => ['data' => [
                    'type'          => 'posts',
                    'attributes'    => ['content' => 'A reply'],
                    'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]],
                ]],
            ]));

            $this->assertSame(403, $response->getStatusCode(), (string) $response->getBody());
        }

        $this->assertSame(1, $this->database()->table('posts')->where('discussion_id', 1)->count());
    }

    #[Test]
    public function public_discussions_still_take_replies(): void
    {
        $response = $this->send($this->request('POST', '/api/posts', [
            'authenticatedAs' => 2,
            'json'            => ['data' => [
                'type'          => 'posts',
                'attributes'    => ['content' => 'A reply'],
                'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '2']]],
            ]],
        ]));

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function a_private_discussion_can_still_be_read_but_not_changed(): void
    {
        $response = $this->send($this->request('GET', '/api/discussions/1', ['authenticatedAs' => 1]));

        $this->assertSame(200, $response->getStatusCode());

        $attributes = json_decode((string) $response->getBody(), true)['data']['attributes'];

        foreach (['canReply', 'canRename', 'canHide', 'canDelete', 'canEditRecipients', 'canMakePublic'] as $ability) {
            $this->assertArrayHasKey($ability, $attributes);
            $this->assertFalse($attributes[$ability], $ability);
        }
    }

    #[Test]
    public function a_private_discussion_cannot_be_renamed_or_hidden(): void
    {
        foreach ([['title' => 'Renamed'], ['isHidden' => true]] as $attributes) {
            $response = $this->send($this->request('PATCH', '/api/discussions/1', [
                'authenticatedAs' => 1,
                'json'            => ['data' => ['type' => 'discussions', 'id' => '1', 'attributes' => $attributes]],
            ]));

            $this->assertSame(403, $response->getStatusCode(), (string) $response->getBody());
        }

        $discussion = $this->database()->table('discussions')->find(1);
        $this->assertSame('Private', $discussion->title);
        $this->assertNull($discussion->hidden_at);
    }

    #[Test]
    public function recipients_cannot_change_not_even_by_leaving(): void
    {
        foreach ([2 => [1, 2], 3 => [1, 2]] as $actorId => $remaining) {
            $response = $this->send($this->request('PATCH', '/api/discussions/1', [
                'authenticatedAs' => $actorId,
                'json'            => ['data' => ['type' => 'discussions', 'id' => '1', 'relationships' => [
                    'recipientUsers' => ['data' => array_map(fn (int $id) => ['type' => 'users', 'id' => (string) $id], $remaining)],
                ]]],
            ]));

            $this->assertSame(403, $response->getStatusCode(), (string) $response->getBody());
        }

        $this->assertSame(3, $this->database()->table('recipients')->where('discussion_id', 1)->whereNull('removed_at')->count());
    }

    #[Test]
    public function posts_in_a_private_discussion_cannot_be_edited_or_hidden(): void
    {
        foreach ([1, 2] as $actorId) {
            foreach ([['content' => 'Edited'], ['isHidden' => true]] as $attributes) {
                $response = $this->send($this->request('PATCH', '/api/posts/1', [
                    'authenticatedAs' => $actorId,
                    'json'            => ['data' => ['type' => 'posts', 'id' => '1', 'attributes' => $attributes]],
                ]));

                $this->assertSame(403, $response->getStatusCode(), (string) $response->getBody());
            }
        }

        $response = $this->send($this->request('DELETE', '/api/posts/1', ['authenticatedAs' => 1]));
        $this->assertSame(403, $response->getStatusCode());

        $post = $this->database()->table('posts')->find(1);
        $this->assertSame('<t><p>Private</p></t>', $post->content);
        $this->assertNull($post->hidden_at);
    }

    #[Test]
    public function listing_frozen_discussions_and_their_posts_loads_recipients_once(): void
    {
        $discussions = $this->send($this->request('GET', '/api/discussions', ['authenticatedAs' => 2])->withQueryParams(['filter' => ['private' => 'true']]));
        $this->assertSame(200, $discussions->getStatusCode());
        $this->assertCount(8, json_decode((string) $discussions->getBody(), true)['data']);

        // Posts without their discussion included, which the policy still asks about.
        $posts = $this->send($this->request('GET', '/api/posts', ['authenticatedAs' => 2])->withQueryParams(['filter' => ['author' => 'normal'], 'include' => 'user']));
        $this->assertSame(200, $posts->getStatusCode());

        $data = collect(json_decode((string) $posts->getBody(), true)['data'])->keyBy('id');
        $this->assertGreaterThan(5, $data->count());
        $this->assertFalse($data['10']['attributes']['canEdit']);
        $this->assertTrue($data['2']['attributes']['canEdit']);
    }
}
