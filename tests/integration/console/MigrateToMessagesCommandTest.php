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

use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Messages\DialogMessage\Event\Created;
use Flarum\Testing\integration\ConsoleTestCase;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\User\User;
use FoF\Byobu\Migration\Freeze;
use PHPUnit\Framework\Attributes\Test;

class MigrateToMessagesCommandTest extends ConsoleTestCase
{
    use RetrievesAuthorizedUsers;

    protected const FRIENDS = 10;

    protected static int $created = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-messages', 'fof-byobu');

        self::$created = 0;
        $this->extend((new Extend\Event())->listen(Created::class, fn () => self::$created++));

        $user = fn (int $id, string $name, array $extra = []) => $extra + ['id' => $id, 'username' => $name, 'email' => "$name@example.com", 'password' => 'too-obscure', 'is_email_confirmed' => 1];
        $recipient = fn (int $id, int $discussionId, ?int $userId, ?int $groupId, ?string $removedAt = null) => ['id' => $id, 'discussion_id' => $discussionId, 'user_id' => $userId, 'group_id' => $groupId, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00', 'removed_at' => $removedAt];
        $post = fn (int $id, int $discussionId, int $number, ?int $userId, string $type, string $content, array $extra = []) => $extra + ['id' => $id, 'discussion_id' => $discussionId, 'number' => $number, 'user_id' => $userId, 'type' => $type, 'content' => $content, 'created_at' => "2024-01-0$number 00:00:00", 'is_private' => 0];
        $discussion = fn (int $id, string $title, bool $private, int $lastPostId, array $extra = []) => $extra + ['id' => $id, 'title' => $title, 'slug' => "d$id", 'comment_count' => 1, 'participant_count' => 1, 'created_at' => '2024-01-01 00:00:00', 'last_posted_at' => '2024-01-01 00:00:00', 'is_private' => $private, 'user_id' => 2, 'first_post_id' => $lastPostId, 'last_post_id' => $lastPostId, 'last_post_number' => 1];

        $this->prepareDatabase([
            User::class => [
                $this->normalUser() + ['comment_count' => 99],
                $user(3, 'alice'),
                $user(4, 'bob'),
                $user(5, 'carol'),
                $user(6, 'dave', ['blocks_byobu_pd' => 1, 'preferences' => '{"followAfterReply":true}']),
                $user(7, 'erin', ['marked_all_as_read_at' => '2024-02-01 00:00:00']),
            ],
            Group::class => [
                ['id' => self::FRIENDS, 'name_singular' => 'Friend', 'name_plural' => 'Friends', 'color' => null, 'icon' => null, 'is_hidden' => 0],
            ],
            'group_user' => [
                ['user_id' => 5, 'group_id' => self::FRIENDS],
                ['user_id' => 6, 'group_id' => self::FRIENDS],
                ['user_id' => 7, 'group_id' => self::FRIENDS],
            ],
            'discussions' => [
                $discussion(1, 'Planning the trip', true, 6, ['last_posted_at' => '2024-01-06 00:00:00', 'first_post_id' => 1, 'last_post_number' => 6]),
                $discussion(2, 'Public', false, 7),
                $discussion(3, 'Everyone left', true, 8),
                $discussion(4, 'Hidden by a moderator', true, 9, ['hidden_at' => '2024-01-02 00:00:00', 'hidden_user_id' => 1]),
            ],
            'posts' => [
                $post(1, 1, 1, 2, 'comment', '<t><p>Where shall we go?</p></t>'),
                $post(2, 1, 2, 2, 'recipientsModified', '{"new":{"users":[2,3],"groups":[10]},"old":{"users":[2,3,4],"groups":[]}}'),
                $post(3, 1, 3, 3, 'comment', '<r><p><POSTMENTION discussionid="1" displayname="normal" id="1" number="1">@"normal"#p1</POSTMENTION> The sea</p></r>'),
                $post(4, 1, 4, 2, 'discussionRenamed', '["Trip","Planning the trip"]'),
                $post(5, 1, 5, 5, 'comment', '<r><p>As <POSTMENTION discussionid="2" displayname="normal" id="7" number="1">@"normal"#p7</POSTMENTION> said, and <POSTMENTION discussionid="3" displayname="normal" id="8" number="1">@"normal"#p8</POSTMENTION></p></r>', ['edited_at' => '2024-01-05 01:00:00', 'edited_user_id' => 5, 'ip_address' => '127.0.0.1']),
                $post(6, 1, 6, 3, 'comment', '<t><p>Oops</p></t>', ['hidden_at' => '2024-01-06 01:00:00', 'hidden_user_id' => 1]),
                $post(7, 2, 1, 2, 'comment', '<t><p>Public</p></t>'),
                $post(8, 3, 1, 2, 'comment', '<t><p>Nobody here</p></t>'),
                $post(9, 4, 1, 2, 'comment', '<t><p>Abuse</p></t>'),
                // Private to some, as an extension's whisper would be.
                $post(11, 1, 7, 2, 'comment', '<t><p>Psst</p></t>', ['is_private' => 1, 'created_at' => '2024-01-06 02:00:00']),
            ],
            'recipients' => [
                $recipient(1, 1, 2, null),
                $recipient(2, 1, 3, null),
                $recipient(3, 1, 4, null, '2024-01-02 00:00:00'),
                $recipient(4, 1, null, self::FRIENDS),
                // Still in through the group.
                $recipient(8, 1, 5, null, '2024-01-02 00:00:00'),
                $recipient(5, 3, 2, null, '2024-01-02 00:00:00'),
                $recipient(6, 4, 2, null),
                $recipient(7, 4, 3, null),
            ],
            'notifications' => [
                ['id' => 1, 'user_id' => 3, 'from_user_id' => 2, 'type' => 'byobuPrivateDiscussionCreated', 'subject_id' => 1, 'data' => null, 'created_at' => '2024-01-01 00:00:00', 'is_deleted' => 0],
                ['id' => 2, 'user_id' => 3, 'from_user_id' => 2, 'type' => 'byobuPrivateDiscussionCreated', 'subject_id' => 3, 'data' => null, 'created_at' => '2024-01-01 00:00:00', 'is_deleted' => 0],
            ],
            'discussion_user' => [
                ['user_id' => 2, 'discussion_id' => 1, 'last_read_post_number' => 3, 'last_read_at' => '2024-01-03 00:00:00'],
                ['user_id' => 3, 'discussion_id' => 1, 'last_read_post_number' => 6, 'last_read_at' => '2024-01-06 00:00:00'],
                ['user_id' => 4, 'discussion_id' => 1, 'last_read_post_number' => 2, 'last_read_at' => '2024-01-02 00:00:00'],
                ['user_id' => 5, 'discussion_id' => 1, 'last_read_post_number' => 1, 'last_read_at' => '2024-01-01 00:00:00'],
            ],
        ]);
    }

    protected function migrate(array $options = []): string
    {
        return $this->runCommand(['command' => 'byobu:migrate-to-messages'] + $options);
    }

    protected function ids(iterable $values): array
    {
        return collect($values)->map(fn ($id) => (int) $id)->values()->all();
    }

    #[Test]
    public function without_options_it_only_reports(): void
    {
        $output = $this->migrate();

        $this->assertStringContainsString('Conversations: 1, holding 6 messages.', $output);
        $this->assertStringContainsString('Hidden private discussions, left out: 1.', $output);
        $this->assertStringContainsString('Hidden posts, left out: 1.', $output);
        $this->assertStringContainsString('Posts only some members could see, left out: 1.', $output);
        $this->assertStringNotContainsString('which flarum/messages has no counterpart for', $output);
        $this->assertStringContainsString('1 members refuse private discussions', $output);
        $this->assertStringContainsString('Friends', $output);
        $this->assertArrayNotHasKey('refuseNewMessages', json_decode($this->database()->table('users')->where('id', 6)->value('preferences'), true));
        $this->assertSame(0, $this->database()->table('dialogs')->count());
        $this->assertFalse((bool) $this->database()->table('settings')->where('key', Freeze::SETTING)->value('value'));
        $this->assertStringContainsString('--run adds them to its recipient groups', $output);
        $this->assertNull($this->database()->table('settings')->where('key', 'flarum-messages.recipient_groups')->value('value'));
    }

    #[Test]
    public function it_lets_the_copied_recipient_groups_be_messaged(): void
    {
        $this->setting('flarum-messages.recipient_groups', '[4]');

        $output = $this->migrate(['--run' => true]);

        $this->assertStringContainsString('Added to the recipient groups of flarum/messages, as copied conversations have them: Friends.', $output);
        $this->assertSame([4, self::FRIENDS], json_decode($this->database()->table('settings')->where('key', 'flarum-messages.recipient_groups')->value('value'), true));
    }

    #[Test]
    public function recipient_groups_already_allowed_are_left_as_they_are(): void
    {
        $this->setting('flarum-messages.recipient_groups', '[10,4]');

        $output = $this->migrate(['--run' => true]);

        $this->assertStringNotContainsString('Added to the recipient groups', $output);
        $this->assertSame('[10,4]', $this->database()->table('settings')->where('key', 'flarum-messages.recipient_groups')->value('value'));
    }

    #[Test]
    public function it_copies_a_private_discussion_into_a_group_conversation(): void
    {
        $this->migrate(['--run' => true]);

        $db = $this->database();

        $dialog = $db->table('dialogs')->sole();
        $this->assertSame('group', $dialog->type);
        $this->assertSame('Planning the trip', $dialog->name);
        $this->assertSame(2, (int) $dialog->user_id);
        $this->assertSame((int) $dialog->id, (int) $db->table('byobu_messages_map')->where('discussion_id', 1)->value('dialog_id'));

        $messages = $db->table('dialog_messages')->where('dialog_id', $dialog->id)->orderBy('number')->get();

        $this->assertSame([1, 2, 3, 4, 5, 6], $this->ids($messages->pluck('number')));
        $this->assertSame(['comment', 'usersRemoved', 'groupsAdded', 'comment', 'renamed', 'comment'], $messages->pluck('type')->all());
        $this->assertSame([2, 2, 2, 3, 2, 5], $this->ids($messages->pluck('user_id')));
        $this->assertSame('{"users":[4]}', $messages[1]->content);
        $this->assertSame('{"groups":[10]}', $messages[2]->content);
        $this->assertSame('{"name":"Planning the trip"}', $messages[4]->content);

        $this->assertStringNotContainsString('POSTMENTION', $messages[3]->content);
        $this->assertStringContainsString('<USERMENTION displayname="normal" id="2">@"normal"#2</USERMENTION>', $messages[3]->content);
        $this->assertSame([2], $this->ids($db->table('dialog_message_mentions_user')->where('dialog_message_id', $messages[3]->id)->pluck('mentions_user_id')));

        // A public post is recorded as mentioned; one in another private discussion isn't.
        $this->assertSame([7], $this->ids($db->table('dialog_message_mentions_post')->where('dialog_message_id', $messages[5]->id)->pluck('mentions_post_id')));

        $this->assertNotNull($messages[5]->edited_at);
        $this->assertSame(5, (int) $messages[5]->edited_user_id);
        $this->assertSame('127.0.0.1', $messages[5]->ip_address);
        $this->assertSame(0, $db->table('dialog_messages')->whereNotNull('hidden_at')->count());

        $this->assertSame((int) $messages[0]->id, (int) $dialog->first_message_id);
        $this->assertSame((int) $messages[5]->id, (int) $dialog->last_message_id);
        $this->assertSame(5, (int) $dialog->last_message_user_id);

        $this->assertSame([self::FRIENDS], $this->ids($db->table('dialog_group')->where('dialog_id', $dialog->id)->pluck('group_id')));

        $members = $db->table('dialog_user')->where('dialog_id', $dialog->id)->orderBy('user_id')->get()->keyBy('user_id');

        // Bob was removed, and has left. Dave is in the group, with nothing read to keep.
        $this->assertSame([2, 3, 4, 5, 7], $this->ids($members->keys()));
        $this->assertSame([true, true, false, false, false], $members->map(fn ($member) => (bool) $member->is_recipient)->values()->all());
        $this->assertSame([4], $this->ids($members->whereNotNull('left_at')->keys()));
        $this->assertSame([0], $this->ids($members->pluck('last_notified_message_id')->unique()));

        $this->assertSame([
            2 => (int) $messages[3]->id,
            3 => (int) $messages[5]->id,
            // Up to the post that took him out, which became two notices.
            4 => (int) $messages[2]->id,
            5 => (int) $messages[0]->id,
            // Erin marked everything read after the last post.
            7 => (int) $messages[5]->id,
        ], $members->map(fn ($member) => (int) $member->last_read_message_id)->all());

        $this->assertSame(1, $db->table('dialogs')->count());
        $this->assertTrue((bool) $db->table('settings')->where('key', Freeze::SETTING)->value('value'));
        $this->assertSame((int) $messages[5]->id, (int) $db->table('settings')->where('key', 'flarum-messages.read_receipts_after')->value('value'));
    }

    #[Test]
    public function nobody_is_notified(): void
    {
        $this->migrate(['--run' => true]);

        $this->assertSame(0, self::$created, 'Messages notifies members of each message it is told was created.');
        $this->assertSame([1, 2], $this->ids($this->database()->table('notifications')->orderBy('id')->pluck('id')));
    }

    #[Test]
    public function the_conversation_is_seen_by_its_members_only(): void
    {
        $this->migrate(['--run' => true]);

        foreach ([2 => true, 3 => true, 5 => true, 6 => true, 4 => false] as $userId => $sees) {
            $response = $this->send($this->request('GET', '/api/dialogs', ['authenticatedAs' => $userId]));

            $this->assertSame(200, $response->getStatusCode());
            $this->assertCount($sees ? 1 : 0, json_decode((string) $response->getBody(), true)['data'], "User $userId");
        }
    }

    #[Test]
    public function running_again_copies_nothing_twice(): void
    {
        $this->migrate(['--run' => true]);
        $output = $this->migrate(['--run' => true]);

        $this->assertStringContainsString('Conversations: 0', $output);
        $this->assertSame(1, $this->database()->table('dialogs')->count());
        $this->assertSame(6, $this->database()->table('dialog_messages')->count());
    }

    #[Test]
    public function purging_deletes_only_what_was_copied(): void
    {
        $this->migrate(['--run' => true]);
        $this->migrate(['--purge' => true, '--force' => true]);

        $db = $this->database();

        $this->assertSame([2, 3, 4], $this->ids($db->table('discussions')->orderBy('id')->pluck('id')));
        $this->assertSame(0, $db->table('posts')->where('discussion_id', 1)->count());
        $this->assertSame(0, $db->table('byobu_messages_map')->count());
        $this->assertSame(6, $db->table('dialog_messages')->count());
        // Posts 7, 8 and 9 are left.
        $this->assertSame(3, (int) $db->table('users')->where('id', 2)->value('comment_count'));
        // Only the one about the purged discussion goes.
        $this->assertSame([2], $this->ids($db->table('notifications')->pluck('id')));
        $this->assertSame(0, $db->table('discussion_user')->where('discussion_id', 1)->count());
    }

    #[Test]
    public function purging_keeps_a_discussion_written_to_after_it_was_copied(): void
    {
        $this->migrate(['--run' => true]);

        // As a reply already past its permission check when the freeze began would.
        $this->database()->table('posts')->insert(['id' => 10, 'discussion_id' => 1, 'number' => 8, 'user_id' => 3, 'type' => 'comment', 'content' => '<t><p>Late</p></t>', 'created_at' => '2024-01-07 00:00:00', 'is_private' => 0]);

        $output = $this->migrate(['--purge' => true, '--force' => true]);

        $this->assertStringContainsString('Kept, as they changed after being copied: 1.', $output);
        $this->assertSame(8, $this->database()->table('posts')->where('discussion_id', 1)->count());
    }

    #[Test]
    public function purging_keeps_a_discussion_whose_conversation_is_gone(): void
    {
        $this->migrate(['--run' => true]);

        $this->database()->table('dialogs')->update(['first_message_id' => null, 'last_message_id' => null]);
        $this->database()->table('dialog_messages')->delete();
        $this->database()->table('dialogs')->delete();

        $output = $this->migrate(['--purge' => true, '--force' => true]);

        $this->assertStringContainsString('Kept, as their conversation in flarum/messages is gone or missing messages: 1.', $output);
        $this->assertSame(1, $this->database()->table('discussions')->where('id', 1)->count());
    }

    #[Test]
    public function purging_keeps_a_discussion_whose_conversation_lost_a_message(): void
    {
        $this->migrate(['--run' => true]);

        $this->database()->table('dialog_messages')->where('number', 4)->delete();

        // A message sent since the copy doesn't make up for it.
        $dialogId = $this->database()->table('dialogs')->value('id');
        $this->database()->table('dialog_messages')->insert(['dialog_id' => $dialogId, 'user_id' => 3, 'type' => 'comment', 'content' => '<t><p>New</p></t>', 'number' => 7, 'created_at' => '2024-03-01 00:00:00', 'updated_at' => '2024-03-01 00:00:00']);

        $output = $this->migrate(['--purge' => true, '--force' => true]);

        $this->assertStringContainsString('Kept, as their conversation in flarum/messages is gone or missing messages: 1.', $output);
        $this->assertSame(1, $this->database()->table('discussions')->where('id', 1)->count());
    }

    #[Test]
    public function purging_needs_a_migration_first(): void
    {
        $this->migrate(['--purge' => true, '--force' => true]);

        $this->assertSame(4, $this->database()->table('discussions')->count());
    }

    #[Test]
    public function recipient_changes_become_notices(): void
    {
        $db = $this->database();
        $post = fn (int $id, int $number, ?int $userId, string $type, string $content) => ['id' => $id, 'discussion_id' => 5, 'number' => $number, 'user_id' => $userId, 'type' => $type, 'content' => $content, 'created_at' => "2024-01-0$number 00:00:00", 'is_private' => 0];
        $recipient = fn (?int $userId, ?int $groupId, ?string $removedAt = null) => ['discussion_id' => 5, 'user_id' => $userId, 'group_id' => $groupId, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00', 'removed_at' => $removedAt];

        $db->table('discussions')->insert(['id' => 5, 'title' => 'Comings and goings', 'slug' => 'd5', 'comment_count' => 1, 'participant_count' => 2, 'created_at' => '2024-01-01 00:00:00', 'last_posted_at' => '2024-01-01 00:00:00', 'is_private' => true, 'user_id' => 2, 'last_post_number' => 5]);
        $db->table('posts')->insert([
            $post(21, 1, 2, 'comment', '<t><p>Hello</p></t>'),
            // Who it started with.
            $post(22, 2, 2, 'recipientsModified', '{"new":{"users":[2,3,4],"groups":[]},"old":{"users":[],"groups":[]}}'),
            // Alice took herself and Bob out, and the group in.
            $post(23, 3, 3, 'recipientsModified', '{"new":{"users":[2],"groups":[10]},"old":{"users":[2,3,4],"groups":[]}}'),
            $post(24, 4, 1, 'recipientsModified', '{"new":{"users":[2,6],"groups":[10]},"old":{"users":[2],"groups":[10]}}'),
            // By an account deleted since.
            $post(25, 5, null, 'recipientsModified', '{"new":{"users":[2,6],"groups":[]},"old":{"users":[2,6],"groups":[10]}}'),
        ]);
        $db->table('discussions')->where('id', 5)->update(['first_post_id' => 21, 'last_post_id' => 25]);
        $db->table('recipients')->insert([
            $recipient(2, null),
            $recipient(3, null, '2024-01-03 00:00:00'),
            // Taken out twice.
            $recipient(4, null, '2024-01-01 12:00:00'),
            $recipient(4, null, '2024-01-03 00:00:00'),
            $recipient(6, null),
            $recipient(null, self::FRIENDS, '2024-01-05 00:00:00'),
        ]);

        $this->migrate(['--run' => true]);

        $dialog = $db->table('dialogs')->where('id', $db->table('byobu_messages_map')->where('discussion_id', 5)->value('dialog_id'))->first();
        $messages = $db->table('dialog_messages')->where('dialog_id', $dialog->id)->orderBy('number')->get();

        $this->assertSame(['comment', 'userLeft', 'usersRemoved', 'groupsAdded', 'usersAdded', 'groupsRemoved'], $messages->pluck('type')->all());
        $this->assertSame([2, 3, 3, 3, 1, null], $messages->pluck('user_id')->map(fn ($id) => $id === null ? null : (int) $id)->all());
        $this->assertSame(['{}', '{"users":[4]}', '{"groups":[10]}', '{"users":[6]}', '{"groups":[10]}'], $messages->slice(1)->pluck('content')->values()->all());

        // The admin only changed who was in it.
        $this->assertFalse((bool) $dialog->anyone_can_reply);
        $this->assertSame(2, (int) $dialog->user_id);

        $members = $db->table('dialog_user')->where('dialog_id', $dialog->id)->get()->keyBy('user_id');

        $this->assertSame([2, 3, 4, 6], $this->ids($members->keys()->sort()));
        $this->assertSame([2, 6], $this->ids($members->whereNull('left_at')->keys()->sort()));
        $this->assertSame('2024-01-03 00:00:00', (string) $members[3]->left_at);
        $this->assertSame('2024-01-03 00:00:00', (string) $members[4]->left_at);

        $response = $this->send($this->request('GET', '/api/dialog-messages', ['authenticatedAs' => 2])->withQueryParams(['filter' => ['dialog' => (string) $dialog->id]]));
        $notices = collect(json_decode((string) $response->getBody(), true)['data'])->sortBy('attributes.number')->values();

        $this->assertSame(['users' => [4]], $notices[2]['attributes']['eventData']);
        $this->assertSame(['groups' => [10]], $notices[5]['attributes']['eventData']);
    }

    #[Test]
    public function a_discussion_whose_starter_was_deleted_has_no_starter(): void
    {
        $this->database()->table('discussions')->where('id', 1)->update(['user_id' => null]);

        $this->migrate(['--run' => true]);

        $this->assertNull($this->database()->table('dialogs')->sole()->user_id);
    }

    #[Test]
    public function a_starter_who_is_not_among_its_recipients_starts_nothing(): void
    {
        // Erin reads it only through the Friends group.
        $this->database()->table('discussions')->where('id', 1)->update(['user_id' => 7]);

        $this->migrate(['--run' => true]);

        $this->assertNull($this->database()->table('dialogs')->sole()->user_id);
    }

    #[Test]
    public function a_discussion_with_no_comment_to_copy_is_left_out(): void
    {
        $this->database()->table('posts')->whereIn('id', [1, 3, 5])->update(['hidden_at' => '2024-01-07 00:00:00']);

        $output = $this->migrate(['--run' => true]);

        $this->assertStringContainsString('Left out with nothing in them to copy: 1.', $output);
        $this->assertSame(0, $this->database()->table('dialogs')->count());
    }

    #[Test]
    public function it_needs_messages_migrated_far_enough(): void
    {
        $this->database()->table('migrations')->where('migration', '2026_12_01_000003_change_dialog_messages_content_to_mediumtext')->delete();

        $output = $this->migrate(['--run' => true]);

        $this->assertStringContainsString('Enable flarum/messages 2.1.0-beta.3 or later', $output);
        $this->assertSame(0, $this->database()->table('dialogs')->count());
    }

    #[Test]
    public function a_member_who_refuses_private_discussions_refuses_new_conversations(): void
    {
        $this->migrate(['--run' => true]);

        $preferences = fn () => json_decode($this->database()->table('users')->where('id', 6)->value('preferences'), true);

        $this->assertSame(['followAfterReply' => true, 'refuseNewMessages' => true], $preferences());

        // Changing their mind in Messages sticks.
        $this->database()->table('users')->where('id', 6)->update(['preferences' => '{"followAfterReply":true,"refuseNewMessages":false}']);
        $this->migrate(['--run' => true]);

        $this->assertFalse($preferences()['refuseNewMessages']);
        $this->assertStringNotContainsString('refuse private discussions', $this->migrate());
    }

    #[Test]
    public function replies_to_posts_purging_deletes_no_longer_point_at_them(): void
    {
        $this->prepareDatabase([
            'discussions' => [
                ['id' => 5, 'title' => 'Another private one', 'slug' => 'd5', 'comment_count' => 1, 'participant_count' => 1, 'created_at' => '2024-01-01 00:00:00', 'last_posted_at' => '2024-01-01 00:00:00', 'is_private' => true, 'user_id' => 4, 'first_post_id' => 14, 'last_post_id' => 14, 'last_post_number' => 1],
            ],
            'posts' => [
                // By an account since deleted.
                ['id' => 12, 'discussion_id' => 1, 'number' => 8, 'user_id' => null, 'type' => 'comment', 'content' => '<t><p>Gone</p></t>', 'created_at' => '2024-01-07 00:00:00', 'is_private' => 0],
                // Replies to it, to a hidden post of this discussion, and to a post of another one being copied.
                ['id' => 13, 'discussion_id' => 1, 'number' => 9, 'user_id' => 2, 'type' => 'comment', 'content' => '<r><p><POSTMENTION discussionid="1" displayname="[deleted]" id="12" number="8">@"[deleted]"#p12</POSTMENTION> <POSTMENTION discussionid="1" displayname="alice" id="6" number="6">@"alice"#p6</POSTMENTION> <POSTMENTION discussionid="5" displayname="bob" id="14" number="1">@"bob"#p14</POSTMENTION></p></r>', 'created_at' => '2024-01-08 00:00:00', 'is_private' => 0],
                ['id' => 14, 'discussion_id' => 5, 'number' => 1, 'user_id' => 4, 'type' => 'comment', 'content' => '<t><p>Elsewhere</p></t>', 'created_at' => '2024-01-01 00:00:00', 'is_private' => 0],
            ],
            'recipients' => [
                ['id' => 9, 'discussion_id' => 5, 'user_id' => 4, 'group_id' => null, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00', 'removed_at' => null],
            ],
        ]);

        $output = $this->migrate(['--run' => true]);

        $db = $this->database();
        $message = $db->table('dialog_messages')
            ->where('dialog_id', $db->table('byobu_messages_map')->where('discussion_id', 1)->value('dialog_id'))
            ->orderByDesc('number')->first();

        $this->assertSame('<r><p>@[deleted] <USERMENTION displayname="alice" id="3">@"alice"#3</USERMENTION> <USERMENTION displayname="bob" id="4">@"bob"#4</USERMENTION></p></r>', $message->content);
        $this->assertSame([3, 4], $this->ids($db->table('dialog_message_mentions_user')->where('dialog_message_id', $message->id)->orderBy('mentions_user_id')->pluck('mentions_user_id')));
        $this->assertStringContainsString('Replies to posts in private discussions, which become mentions of their author: 4.', $output);
    }

    #[Test]
    public function each_member_who_refuses_is_counted_once(): void
    {
        $this->prepareDatabase([
            User::class => [
                ['id' => 8, 'username' => 'frank', 'email' => 'frank@example.com', 'password' => 'too-obscure', 'is_email_confirmed' => 1, 'blocks_byobu_pd' => 1, 'preferences' => null],
            ],
        ]);

        $output = $this->migrate(['--run' => true]);

        $this->assertStringContainsString('2 members who refuse private discussions now refuse new conversations.', $output);
        $this->assertSame(['refuseNewMessages' => true], json_decode($this->database()->table('users')->where('id', 8)->value('preferences'), true));
    }

    #[Test]
    public function a_post_longer_than_text_holds_is_copied_whole(): void
    {
        $content = '<t><p>'.str_repeat('a', 70000).'</p></t>';
        $this->database()->table('posts')->where('id', 1)->update(['content' => $content]);

        $this->migrate(['--run' => true]);

        $this->assertSame($content, $this->database()->table('dialog_messages')->where('number', 1)->value('content'));
    }
}
