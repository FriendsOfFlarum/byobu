<?php

/*
 * This file is part of fof/byobu.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Byobu\Tests\integration\console;

use Flarum\Group\Group;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\ConsoleTestCase;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\User\User;
use FoF\Byobu\Migration\Freeze;
use FoF\Byobu\Migration\MessagesMigrator;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;

class MigrateReactionsToMessagesTest extends ConsoleTestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-messages', 'fof-reactions', 'fof-byobu');

        $user = fn (int $id, string $name) => ['id' => $id, 'username' => $name, 'email' => "$name@example.com", 'password' => 'too-obscure', 'is_email_confirmed' => 1];
        $post = fn (int $id, int $number, int $userId) => ['id' => $id, 'discussion_id' => 1, 'number' => $number, 'user_id' => $userId, 'type' => 'comment', 'content' => "<t><p>Post $number</p></t>", 'created_at' => "2024-01-0$number 00:00:00", 'is_private' => 0];
        $reaction = fn (int $id, int $postId, int $userId, ?int $reactionId) => ['id' => $id, 'post_id' => $postId, 'user_id' => $userId, 'reaction_id' => $reactionId, 'created_at' => '2024-01-05 00:00:00', 'updated_at' => '2024-01-06 00:00:00'];

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                $user(3, 'alice'),
                $user(4, 'bob'),
            ],
            'discussions' => [
                ['id' => 1, 'title' => 'Plans', 'slug' => 'd1', 'comment_count' => 2, 'participant_count' => 2, 'created_at' => '2024-01-01 00:00:00', 'last_posted_at' => '2024-01-02 00:00:00', 'is_private' => true, 'user_id' => 2, 'first_post_id' => 1, 'last_post_id' => 2, 'last_post_number' => 2],
            ],
            'posts' => [
                $post(1, 1, 2),
                $post(2, 2, 3),
            ],
            'recipients' => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 2, 'group_id' => null, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00'],
                ['id' => 2, 'discussion_id' => 1, 'user_id' => 3, 'group_id' => null, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00'],
                ['id' => 3, 'discussion_id' => 1, 'user_id' => 4, 'group_id' => null, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00'],
            ],
            'post_reactions' => [
                $reaction(1, 1, 3, 1),
                $reaction(2, 1, 4, 2),
                $reaction(3, 2, 2, 1),
                // Taken back: fof/reactions keeps the row without a reaction.
                $reaction(4, 2, 4, null),
            ],
        ]);
    }

    protected function migrate(array $options = []): string
    {
        return $this->runCommand(['command' => 'byobu:migrate-to-messages'] + $options);
    }

    #[Test]
    public function reactions_are_copied_onto_the_messages(): void
    {
        $this->migrate(['--run' => true]);

        $db = $this->database();
        $messages = $db->table('dialog_messages')->orderBy('number')->pluck('id')->map(fn ($id) => (int) $id)->all();

        $copied = $db->table('dialog_message_reactions')->orderBy('dialog_message_id')->orderBy('user_id')->get()
            ->map(fn ($row) => [(int) $row->dialog_message_id, (int) $row->user_id, (int) $row->reaction_id])->all();

        $this->assertSame([
            [$messages[0], 3, 1],
            [$messages[0], 4, 2],
            [$messages[1], 2, 1],
        ], $copied);

        $first = $db->table('dialog_message_reactions')->where('user_id', 3)->sole();
        $this->assertStringStartsWith('2024-01-05', (string) $first->created_at);
        $this->assertStringStartsWith('2024-01-06', (string) $first->updated_at);
    }

    #[Test]
    public function a_discussion_with_reactions_is_purged_once_copied(): void
    {
        $this->migrate(['--run' => true]);
        $output = $this->migrate(['--purge' => true, '--force' => true]);

        $this->assertStringContainsString('1 discussions deleted.', $output);
        $this->assertSame(3, $this->database()->table('dialog_message_reactions')->count());
    }

    #[Test]
    public function purging_keeps_a_discussion_reacted_to_after_it_was_copied(): void
    {
        $this->migrate(['--run' => true]);

        $this->database()->table('post_reactions')->where('id', 4)->update(['reaction_id' => 3]);

        $output = $this->migrate(['--purge' => true, '--force' => true]);

        $this->assertStringContainsString('Kept, as they changed after being copied: 1.', $output);
    }

    #[Test]
    public function purging_keeps_a_discussion_whose_members_swapped_reactions_after_it_was_copied(): void
    {
        $this->migrate(['--run' => true]);

        $db = $this->database();
        $db->table('post_reactions')->where('id', 1)->update(['reaction_id' => 2]);
        $db->table('post_reactions')->where('id', 2)->update(['reaction_id' => 1]);

        $output = $this->migrate(['--purge' => true, '--force' => true]);

        $this->assertStringContainsString('Kept, as they changed after being copied: 1.', $output);
    }

    #[Test]
    public function a_discussion_without_reactions_keeps_the_fingerprint_of_earlier_releases(): void
    {
        $this->database()->table('post_reactions')->delete();

        $this->migrate(['--run' => true]);

        $container = $this->app()->getContainer();
        $release = new class($container->make(ConnectionInterface::class), $container->make(SettingsRepositoryInterface::class)) extends MessagesMigrator {
            /** As 2.1.1 computed it. */
            public function fingerprintOf(object $discussion): string
            {
                $posts = $this->source((int) $discussion->id)[0]->sortBy('id')->values();
                $fields = ['id', 'number', 'type', 'created_at', 'edited_at', 'hidden_at', 'is_approved', 'is_private'];

                $likes = $this->hasTable('post_likes')
                    ? $this->db->table('post_likes')->whereIn('post_id', $this->db->table('posts')->select('id')->where('discussion_id', $discussion->id))
                        ->groupBy('post_id')->orderBy('post_id')->selectRaw('post_id, count(*) as aggregate')->pluck('aggregate', 'post_id')->all()
                    : [];

                return sha1(json_encode([
                    [$discussion->title, $discussion->hidden_at, (bool) $discussion->is_private],
                    $posts->map(fn (object $post) => [
                        ...array_map(fn (string $field) => isset($post->$field) ? (string) $post->$field : null, $fields),
                        sha1((string) $post->content),
                    ])->all(),
                    array_map('intval', $likes),
                ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            }
        };

        $discussion = $this->database()->table('discussions')->find(1);

        $this->assertSame($release->fingerprintOf($discussion), $this->database()->table('byobu_messages_map')->where('discussion_id', 1)->value('fingerprint'));
    }

    #[Test]
    public function copying_is_refused_while_reactions_cannot_be_copied(): void
    {
        $container = $this->app()->getContainer();
        $container->instance(MessagesMigrator::class, new class($container->make(ConnectionInterface::class), $container->make(SettingsRepositoryInterface::class)) extends MessagesMigrator {
            protected function hasTable(string $table): bool
            {
                return $table !== 'dialog_message_reactions' && parent::hasTable($table);
            }
        });

        $this->assertStringContainsString("3 reactions to private posts can't be copied yet, and --run refuses", $this->migrate());

        $output = $this->migrate(['--run' => true]);

        $this->assertStringContainsString("3 reactions to private posts can't be copied yet", $output);
        $this->assertFalse((bool) $this->database()->table('settings')->where('key', Freeze::SETTING)->value('value'));
        $this->assertSame(0, $this->database()->table('dialogs')->count());
    }

    #[Test]
    public function reactions_cannot_be_cleared_once_frozen(): void
    {
        $this->database()->table('group_permission')->insert(['group_id' => Group::MEMBER_ID, 'permission' => 'discussion.deleteReactionsPosts']);

        $clear = fn (int $reactionId) => $this->send($this->request('DELETE', "/api/posts/1/reactions/type/$reactionId", ['authenticatedAs' => 3]));

        $response = $clear(2);
        $this->assertLessThan(300, $response->getStatusCode(), (string) $response->getBody());

        $this->migrate(['--run' => true]);

        $response = $clear(1);
        $this->assertSame(403, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([1], $this->database()->table('post_reactions')->where('post_id', 1)->pluck('reaction_id')->map(fn ($id) => (int) $id)->all());
    }

    #[Test]
    public function only_reactions_that_would_be_copied_are_counted(): void
    {
        $this->database()->table('posts')->insert(['id' => 3, 'discussion_id' => 1, 'number' => 3, 'user_id' => 4, 'type' => 'comment', 'content' => '<t><p>Hidden</p></t>', 'created_at' => '2024-01-03 00:00:00', 'hidden_at' => '2024-01-04 00:00:00', 'is_private' => 0]);
        $this->database()->table('post_reactions')->insert(['id' => 5, 'post_id' => 3, 'user_id' => 3, 'reaction_id' => 1]);

        // Neither the reaction taken back nor the one to a hidden post.
        $this->assertSame(3, $this->app()->getContainer()->make(MessagesMigrator::class)->reactionsToCopy());
    }
}
