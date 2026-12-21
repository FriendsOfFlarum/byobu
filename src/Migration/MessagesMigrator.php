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

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Messages\Access\MessagingPermission;
use Flarum\Notification\Notification;
use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use RuntimeException;
use s9e\TextFormatter\Utils;

/**
 * Writes only through the query builder: a model or domain event would notify,
 * mail or push to the people in the conversations.
 */
class MessagesMigrator
{
    /** flarum/messages' GroupNames::MAX_LENGTH, which renaming a group is held to. */
    public const NAME_LENGTH = 50;

    /** flarum/messages' ReadReceipts::AFTER_SETTING. */
    public const READ_RECEIPTS_AFTER = 'flarum-messages.read_receipts_after';

    /** flarum/messages' RecipientGroups::SETTING. */
    public const RECIPIENT_GROUPS = 'flarum-messages.recipient_groups';

    /** flarum/messages' NewRecipients::REFUSE_PREFERENCE. */
    public const REFUSE_PREFERENCE = 'refuseNewMessages';

    protected const INSERT_CHUNK = 200;

    protected const MENTIONS = [
        'USERMENTION'  => ['dialog_message_mentions_user', 'mentions_user_id', 'users'],
        'POSTMENTION'  => ['dialog_message_mentions_post', 'mentions_post_id', 'posts'],
        'GROUPMENTION' => ['dialog_message_mentions_group', 'mentions_group_id', 'groups'],
        'TAGMENTION'   => ['dialog_message_mentions_tag', 'mentions_tag_id', 'tags'],
    ];

    /** @var array<string, bool> */
    protected array $schema = [];

    public function __construct(protected ConnectionInterface $db, protected SettingsRepositoryInterface $settings)
    {
    }

    /**
     * Whether the installed flarum/messages stops conversation starters taking
     * administrators out, and its migrations have run up to the one that lets a
     * message hold a post of any length (on MySQL a shorter column cuts it off).
     */
    public function messagesReady(): bool
    {
        // @phpstan-ignore function.alreadyNarrowedType
        return method_exists(MessagingPermission::class, 'canRemoveAdministrators')
            && $this->hasTable('dialog_group')
            && $this->db->table('migrations')
                ->where('extension', 'flarum-messages')
                ->where('migration', '2026_12_01_000003_change_dialog_messages_content_to_mediumtext')
                ->exists();
    }

    /**
     * Private discussions with someone still in them, not yet copied. Hidden
     * ones are left out: their recipients would see them again in Messages.
     */
    public function pending(): Builder
    {
        return $this->private()
            ->whereNull('discussions.hidden_at')
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('byobu_messages_map')
                ->whereColumn('byobu_messages_map.discussion_id', 'discussions.id'));
    }

    public function hidden(): int
    {
        return $this->private()->whereNotNull('discussions.hidden_at')->count();
    }

    public function migrated(): int
    {
        return $this->db->table('byobu_messages_map')->count();
    }

    public function plan(object $discussion, bool $withMembers = true): ConversationPlan
    {
        [$posts, $recipients] = $this->source((int) $discussion->id);
        $fingerprint = $this->fingerprint($discussion, $posts);

        $approval = $this->hasColumn('posts', 'is_approved');
        $left = ['unapproved' => 0, 'hidden' => 0, 'private' => 0];

        // Messages shows everyone in a conversation every message, a hidden one as deleted. Core showed
        // these posts only to some: their author, moderators, or whoever an extension's scope lets in.
        $posts = $posts->filter(function (object $post) use ($approval, &$left) {
            $reason = match (true) {
                $approval && !$post->is_approved => 'unapproved',
                $post->hidden_at !== null        => 'hidden',
                (bool) $post->is_private         => 'private',
                default                          => null,
            };

            if ($reason !== null) {
                $left[$reason]++;
            }

            return $reason === null;
        });

        $authors = $this->repliedToAuthors($posts);

        $messages = [];
        $dropped = [];
        $rewritten = 0;

        foreach ($posts as $post) {
            $rows = $this->messageRows($post, $authors, $rewritten);

            if ($rows === null) {
                $dropped[$post->type] = ($dropped[$post->type] ?? 0) + 1;

                continue;
            }

            foreach ($rows as $row) {
                $messages[] = ['post_id' => (int) $post->id, 'post_number' => (int) $post->number, 'row' => $row];
            }
        }

        $title = trim(mb_substr(trim((string) $discussion->title), 0, self::NAME_LENGTH));

        return new ConversationPlan(
            discussionId: (int) $discussion->id,
            dialog: [
                'type'       => 'group',
                'name'       => $title === '' ? null : $title,
                // Messages lets its starter take members out and bring them back: not someone Byōbu had left out.
                'user_id'    => $recipients->contains(fn (object $recipient) => $recipient->user_id !== null && (int) $recipient->user_id === (int) $discussion->user_id && $recipient->removed_at === null)
                    ? (int) $discussion->user_id
                    : null,
                'created_at' => $discussion->created_at ?? ($messages[0]['row']['created_at'] ?? Carbon::now()),
                'updated_at' => Carbon::now(),
            ],
            messages: $messages,
            members: $withMembers ? $this->members($discussion) : [],
            groups: $recipients->whereNotNull('group_id')->whereNull('removed_at')->pluck('group_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all(),
            dropped: $dropped,
            unapproved: $left['unapproved'],
            hidden: $left['hidden'],
            restricted: $left['private'],
            rewrittenReplies: $rewritten,
            fingerprint: $fingerprint,
        );
    }

    /**
     * @return array{int, int} The conversation's ID and its last message's.
     */
    public function apply(ConversationPlan $plan): array
    {
        return $this->db->transaction(function () use ($plan) {
            $dialogId = (int) $this->db->table('dialogs')->insertGetId($plan->dialog);

            foreach (array_chunk($plan->messages, self::INSERT_CHUNK, true) as $chunk) {
                $this->db->table('dialog_messages')->insert(array_map(
                    fn (array $message, int $index) => $message['row'] + ['dialog_id' => $dialogId, 'number' => $index + 1],
                    $chunk,
                    array_keys($chunk)
                ));
            }

            $ids = $this->db->table('dialog_messages')->where('dialog_id', $dialogId)->orderBy('number')->pluck('id')->map(fn ($id) => (int) $id)->all();

            // flarum/messages tells what is read, and in what order, by ID.
            $sorted = $ids;
            sort($sorted);

            if ($sorted !== $ids || count($ids) !== count($plan->messages)) {
                throw new RuntimeException("Messages of discussion $plan->discussionId were not stored in order.");
            }

            /** @var array<int, int> $messageIds By post ID. */
            $messageIds = [];

            foreach ($plan->messages as $index => $message) {
                if ($message['row']['type'] === 'comment') {
                    $messageIds[$message['post_id']] = $ids[$index];
                }
            }

            $last = end($plan->messages);

            $this->db->table('dialogs')->where('id', $dialogId)->update([
                'first_message_id'     => $ids[0],
                'last_message_id'      => end($ids),
                'last_message_at'      => $last['row']['created_at'],
                'last_message_user_id' => $last['row']['user_id'],
            ]);

            $numbers = array_column($plan->messages, 'post_number');

            foreach (array_chunk($plan->members, self::INSERT_CHUNK, true) as $chunk) {
                $this->db->table('dialog_user')->insert(array_map(fn (int $userId, array $member) => [
                    'dialog_id'            => $dialogId,
                    'user_id'              => $userId,
                    'is_recipient'         => $member['is_recipient'],
                    'joined_at'            => $member['joined_at'],
                    'left_at'              => $member['left_at'],
                    'last_read_message_id' => $this->readUpTo($numbers, $ids, $member['read_number']),
                    'last_read_at'         => $member['last_read_at'],
                    // Messages' mark for an unread period nobody has been emailed about yet. Null would
                    // take the copied unread messages as already emailed, and keep the next one quiet.
                    'last_notified_message_id' => 0,
                ], array_keys($chunk), $chunk));
            }

            $this->db->table('dialog_group')->insert(array_map(fn (int $groupId) => ['dialog_id' => $dialogId, 'group_id' => $groupId], $plan->groups));

            $this->copyLikes($messageIds);
            $this->copyReactions($messageIds);
            $this->recordMentions($plan, $messageIds);

            $this->db->table('byobu_messages_map')->insert([
                'discussion_id'   => $plan->discussionId,
                'dialog_id'       => $dialogId,
                'last_message_id' => end($ids),
                'message_count'   => count($ids),
                'fingerprint'     => $plan->fingerprint,
                'created_at'      => Carbon::now(),
            ]);

            $this->startReadReceiptsAfter((int) end($ids));

            return [$dialogId, (int) end($ids)];
        });
    }

    /**
     * Conversations staff took part in may be answered by anyone in them, as
     * flarum/messages' own upgrade does.
     */
    public function finish(): void
    {
        $this->db->table('dialogs')
            ->whereIn('id', $this->db->table('byobu_messages_map')->select('dialog_id'))
            ->whereIn('id', fn (Builder $query) => $query->select('dialog_id')->from('dialog_messages')
                ->where('type', 'comment')
                ->whereIn('user_id', fn (Builder $query) => $query->select('user_id')->from('group_user')
                    ->where('group_id', Group::ADMINISTRATOR_ID)
                    ->orWhereIn('group_id', fn (Builder $query) => $query->select('group_id')->from('group_permission')
                        ->where('permission', 'dialog.messageUsersWithoutPermission'))))
            ->update(['anyone_can_reply' => true]);
    }

    /**
     * Recipient groups of the discussions still to copy that flarum/messages
     * doesn't let members address.
     *
     * @return Collection<int, string> Their plural names, by ID.
     */
    public function unlistedGroupsToCopy(): Collection
    {
        return $this->unlistedGroups($this->db->table('recipients')->select('group_id')
            ->whereIn('discussion_id', $this->pending()->select('discussions.id'))
            ->whereNotNull('group_id')->whereNull('removed_at'));
    }

    /**
     * Lets members address the groups copied conversations have, as Byōbu let
     * them receive private discussions: otherwise a group taken out of one
     * couldn't be brought back. Who may address groups at all is still
     * flarum/messages' permission.
     *
     * @return Collection<int, string> The plural names of the groups added, by ID.
     */
    public function allowCopiedGroups(): Collection
    {
        $added = $this->unlistedGroups($this->db->table('dialog_group')->select('group_id')
            ->whereIn('dialog_id', $this->db->table('byobu_messages_map')->select('dialog_id')));

        if ($added->isNotEmpty()) {
            $this->settings->set(self::RECIPIENT_GROUPS, json_encode([...$this->recipientGroups(), ...$added->keys()->map(fn ($id) => (int) $id)->all()]));
        }

        return $added;
    }

    /**
     * Guests and members are left out: flarum/messages never lets them be addressed.
     *
     * @return Collection<int, string>
     */
    protected function unlistedGroups(Builder $groupIds): Collection
    {
        return $this->db->table('groups')
            ->whereIn('id', $groupIds)
            ->whereNotIn('id', [...$this->recipientGroups(), Group::GUEST_ID, Group::MEMBER_ID])
            ->orderBy('id')
            ->pluck('name_plural', 'id');
    }

    /**
     * @return list<int>
     */
    protected function recipientGroups(): array
    {
        $ids = json_decode((string) $this->settings->get(self::RECIPIENT_GROUPS, '[]'), true);

        return is_array($ids) ? array_values(array_map('intval', $ids)) : [];
    }

    /**
     * Written to the stored preferences directly: a User model only keeps the
     * preferences of enabled extensions when it saves them.
     *
     * @return int How many members refuse new conversations now.
     */
    public function copyRefusals(): int
    {
        $refusing = fn () => $this->db->table('users')->where('blocks_byobu_pd', true);

        $count = 0;

        // Before those with none, which the update below would give some to count again.
        $refusing()->whereNotNull('preferences')->select('id')->chunkById(500, function (Collection $users) use (&$count) {
            $this->db->transaction(function () use ($users, &$count) {
                // Locked: members can still save other preferences meanwhile.
                foreach ($this->db->table('users')->whereIn('id', $users->pluck('id'))->lockForUpdate()->get(['id', 'preferences']) as $user) {
                    $preferences = json_decode((string) $user->preferences, true);
                    $preferences = is_array($preferences) ? $preferences : [];
                    $preferences[self::REFUSE_PREFERENCE] = true;

                    $this->db->table('users')->where('id', $user->id)->update(['preferences' => json_encode($preferences)]);
                    $count++;
                }
            });
        });

        return $count + $refusing()->whereNull('preferences')->update(['preferences' => json_encode([self::REFUSE_PREFERENCE => true])]);
    }

    /**
     * Byōbu never showed who had read what, so receipts start after the copied
     * messages. The setting is global: receipts on older messages stop too.
     */
    public function startReadReceiptsAfter(?int $messageId = null): void
    {
        $messageId ??= (int) $this->db->table('byobu_messages_map')->max('last_message_id');

        if ($messageId > (int) $this->settings->get(self::READ_RECEIPTS_AFTER, 0)) {
            $this->settings->set(self::READ_RECEIPTS_AFTER, (string) $messageId);
        }
    }

    /**
     * Deletes the copied discussions whose copy is whole and which haven't
     * changed since they were copied.
     *
     * @return array{deleted: int, changed: list<int>, missing: list<int>}
     */
    public function purge(): array
    {
        $changed = [];
        $missing = [];

        $this->db->table('byobu_messages_map')->update(['verified_at' => null]);

        $this->db->table('byobu_messages_map')->chunkById(100, function (Collection $rows) use (&$changed, &$missing) {
            $whole = $this->wholeCopies($rows);
            $discussions = $this->db->table('discussions')->whereIn('id', $rows->pluck('discussion_id'))->get()->keyBy('id');
            $verified = [];

            foreach ($rows as $row) {
                $discussion = $discussions->get($row->discussion_id);

                if (!in_array((int) $row->discussion_id, $whole, true)) {
                    $missing[] = (int) $row->discussion_id;
                } elseif ($discussion === null || $this->fingerprint($discussion) !== $row->fingerprint) {
                    $changed[] = (int) $row->discussion_id;
                } else {
                    $verified[] = (int) $row->discussion_id;
                }
            }

            $this->db->table('byobu_messages_map')->whereIn('discussion_id', $verified)->update(['verified_at' => Carbon::now()]);
        }, 'discussion_id');

        $this->deleteNotificationsAbout($this->db->table('byobu_messages_map')->whereNotNull('verified_at')->select('discussion_id'));

        $deleted = 0;
        $authors = [];

        try {
            while ($rows = $this->db->table('byobu_messages_map')->whereNotNull('verified_at')->orderBy('discussion_id')->limit(100)->get()) {
                if ($rows->isEmpty()) {
                    break;
                }

                $this->db->transaction(function () use ($rows, &$deleted, &$authors, &$missing) {
                    // Again, under lock: Messages deletes a group whose last member leaves.
                    $whole = $this->wholeCopies($rows, true);
                    $gone = $rows->pluck('discussion_id')->map(fn ($id) => (int) $id)->diff($whole)->values()->all();
                    array_push($missing, ...$gone);
                    $this->db->table('byobu_messages_map')->whereIn('discussion_id', $gone)->update(['verified_at' => null]);

                    $ids = $whole;

                    foreach ($this->db->table('posts')->whereIn('discussion_id', $ids)->whereNotNull('user_id')->distinct()->pluck('user_id') as $userId) {
                        $authors[(int) $userId] = true;
                    }

                    // Not every install has foreign keys for these (SQLite has none on discussion_user).
                    $this->db->table('posts')->whereIn('discussion_id', $ids)->delete();
                    $this->db->table('recipients')->whereIn('discussion_id', $ids)->delete();
                    $this->db->table('discussion_user')->whereIn('discussion_id', $ids)->delete();
                    $this->db->table('byobu_messages_map')->whereIn('discussion_id', $ids)->delete();
                    $deleted += $this->db->table('discussions')->whereIn('id', $ids)->delete();
                });
            }
        } finally {
            $this->recountComments(array_keys($authors));
        }

        return ['deleted' => $deleted, 'changed' => $changed, 'missing' => $missing];
    }

    /**
     * Of these copies, those whose conversation still holds every message copied into it.
     *
     * @param Collection<int, \stdClass> $rows Rows of byobu_messages_map.
     *
     * @return list<int> Their discussion IDs.
     */
    protected function wholeCopies(Collection $rows, bool $lock = false): array
    {
        if ($lock) {
            // So Messages can't delete a conversation before the purge commits.
            $this->db->table('dialogs')->whereIn('id', $rows->pluck('dialog_id'))->lockForUpdate()->pluck('id');
        }

        // Messages sent since the copy are newer: only those up to its last message count.
        $copied = $this->db->table('dialog_messages')
            ->join('byobu_messages_map', 'byobu_messages_map.dialog_id', '=', 'dialog_messages.dialog_id')
            ->whereIn('byobu_messages_map.discussion_id', $rows->pluck('discussion_id'))
            ->whereColumn('dialog_messages.id', '<=', 'byobu_messages_map.last_message_id')
            ->groupBy('dialog_messages.dialog_id')
            ->select('dialog_messages.dialog_id')->selectRaw('count(*) as copied')
            ->pluck('copied', 'dialog_id');

        return $rows->filter(fn (object $row) => (int) $copied->get($row->dialog_id, 0) === (int) $row->message_count)
            ->pluck('discussion_id')->map(fn ($id) => (int) $id)->values()->all();
    }

    protected function private(): Builder
    {
        return $this->db->table('discussions')
            ->where('discussions.is_private', true)
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('recipients')
                ->whereColumn('recipients.discussion_id', 'discussions.id')
                ->whereNull('recipients.removed_at'));
    }

    /**
     * @return array{Collection<int, \stdClass>, Collection<int, \stdClass>} The discussion's posts in order, and its recipients.
     */
    protected function source(int $discussionId): array
    {
        return [
            $this->db->table('posts')->where('discussion_id', $discussionId)->orderBy('number')->orderBy('id')->get(),
            $this->db->table('recipients')->where('discussion_id', $discussionId)->orderBy('id')->get(),
        ];
    }

    /**
     * What purging checks is unchanged since the copy: anything written to the
     * discussion afterwards, while unfrozen or by a request already under way
     * when it froze, isn't in Messages. Not who wrote what, or the recipients:
     * deleting an account changes those, and nothing written is lost with them.
     */
    protected function fingerprint(object $discussion, ?Collection $posts = null): string
    {
        $posts = ($posts ?? $this->source((int) $discussion->id)[0])->sortBy('id')->values();
        $fields = ['id', 'number', 'type', 'created_at', 'edited_at', 'hidden_at', 'is_approved', 'is_private'];

        $likes = $this->hasTable('post_likes')
            ? $this->db->table('post_likes')->whereIn('post_id', $this->db->table('posts')->select('id')->where('discussion_id', $discussion->id))
                ->groupBy('post_id')->orderBy('post_id')->selectRaw('post_id, count(*) as aggregate')->pluck('aggregate', 'post_id')->all()
            : [];

        $reactions = $this->hasTable('post_reactions')
            ? $this->db->table('post_reactions')->whereIn('post_id', $this->db->table('posts')->select('id')->where('discussion_id', $discussion->id))
                ->whereNotNull('reaction_id')
                ->orderBy('post_id')->orderBy('user_id')
                ->get(['post_id', 'user_id', 'reaction_id'])
                ->map(fn (object $row) => [(int) $row->post_id, (int) $row->user_id, (int) $row->reaction_id])->all()
            : [];

        return sha1(json_encode([
            [$discussion->title, $discussion->hidden_at, (bool) $discussion->is_private],
            $posts->map(fn (object $post) => [
                ...array_map(fn (string $field) => isset($post->$field) ? (string) $post->$field : null, $fields),
                sha1((string) $post->content),
            ])->all(),
            array_map('intval', $likes),
            // Only when there are some, so copies made before reactions were copied keep their fingerprint.
            ...($reactions === [] ? [] : [$reactions]),
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * @param array<int, int|null> $authors Of the discussion's posts, by post ID.
     *
     * @return list<array<string, mixed>>|null Null for a post with no counterpart.
     */
    protected function messageRows(object $post, array $authors, int &$rewritten): ?array
    {
        $row = [
            'user_id'        => $post->user_id,
            'created_at'     => $post->created_at,
            'updated_at'     => $post->edited_at ?? $post->created_at,
            'ip_address'     => $post->ip_address,
            'edited_at'      => $post->edited_at,
            'edited_user_id' => $post->edited_user_id,
        ];

        switch ($post->type) {
            case 'comment':
                return [$row + ['type' => 'comment', 'content' => $this->rewriteReplies((string) $post->content, $authors, $rewritten)]];

            case 'discussionRenamed':
                $titles = json_decode((string) $post->content, true);
                $name = is_array($titles) && isset($titles[1]) ? trim(mb_substr(trim((string) $titles[1]), 0, self::NAME_LENGTH)) : '';

                return [$row + ['type' => 'renamed', 'content' => json_encode(['name' => $name === '' ? null : $name])]];

            case 'recipientLeft':
                return $post->user_id === null ? null : [$row + ['type' => 'userLeft', 'content' => '{}']];

            case 'recipientsModified':
                return $this->membershipNotices($row, $post->user_id === null ? null : (int) $post->user_id, json_decode((string) $post->content, true));
        }

        return null;
    }

    /**
     * Taking yourself out is leaving in Messages, which doesn't let members
     * remove themselves.
     *
     * @param array<string, mixed> $row
     *
     * @return list<array<string, mixed>>
     */
    protected function membershipNotices(array $row, ?int $actorId, mixed $content): array
    {
        $ids = fn (string $state, string $type) => array_values(array_unique(array_map('intval', (array) ($content[$state][$type] ?? []))));

        // Who a discussion started with, which Messages posts nothing for.
        if (!is_array($content) || ($ids('old', 'users') === [] && $ids('old', 'groups') === [])) {
            return [];
        }

        $notices = [];
        $notice = fn (string $type, array $data = []) => $row + ['type' => $type, 'content' => json_encode((object) $data)];

        $removedUsers = array_values(array_diff($ids('old', 'users'), $ids('new', 'users')));

        if ($actorId !== null && in_array($actorId, $removedUsers, true)) {
            $notices[] = $notice('userLeft');
            $removedUsers = array_values(array_diff($removedUsers, [$actorId]));
        }

        foreach ([
            'usersAdded'    => ['users', array_values(array_diff($ids('new', 'users'), $ids('old', 'users')))],
            'usersRemoved'  => ['users', $removedUsers],
            'groupsAdded'   => ['groups', array_values(array_diff($ids('new', 'groups'), $ids('old', 'groups')))],
            'groupsRemoved' => ['groups', array_values(array_diff($ids('old', 'groups'), $ids('new', 'groups')))],
        ] as $type => [$key, $changed]) {
            if ($changed !== []) {
                $notices[] = $notice($type, [$key => $changed]);
            }
        }

        return $notices;
    }

    /**
     * Who wrote the posts these reply to that purging deletes: any in a private
     * discussion being copied, left-out posts of this one included.
     *
     * @param Collection<int, \stdClass> $posts
     *
     * @return array<int, int|null> By post ID; null for an account since deleted.
     */
    protected function repliedToAuthors(Collection $posts): array
    {
        $ids = $posts->where('type', 'comment')
            ->flatMap(fn (object $post) => Utils::getAttributeValues((string) $post->content, 'POSTMENTION', 'id'))
            ->map(fn ($id) => (int) $id)->unique()->values();

        $authors = [];

        foreach ($ids->chunk(500) as $chunk) {
            $rows = $this->db->table('posts')
                ->whereIn('id', $chunk->all())
                ->whereIn('discussion_id', $this->private()->whereNull('discussions.hidden_at')->select('discussions.id'))
                ->get(['id', 'user_id']);

            foreach ($rows as $row) {
                $authors[(int) $row->id] = $row->user_id === null ? null : (int) $row->user_id;
            }
        }

        return $authors;
    }

    /**
     * flarum/messages can't reply to a message, and purging deletes the posts
     * replied to: such a reply becomes a mention of whoever wrote the post, or
     * plain text once their account is gone.
     *
     * @param array<int, int|null> $authors
     */
    protected function rewriteReplies(string $xml, array $authors, int &$rewritten): string
    {
        if (!str_contains($xml, '<POSTMENTION')) {
            return $xml;
        }

        return preg_replace_callback('#<POSTMENTION\b([^>]*)>.*?</POSTMENTION>#s', function (array $match) use ($authors, &$rewritten) {
            preg_match_all('/(\w+)="([^"]*)"/', $match[1], $pairs, PREG_SET_ORDER);
            $attributes = array_column($pairs, 2, 1);

            $postId = (int) ($attributes['id'] ?? 0);

            // Posts purging keeps go on pointing at them.
            if (!array_key_exists($postId, $authors)) {
                return $match[0];
            }

            $rewritten++;

            $name = $attributes['displayname'] ?? '';
            $userId = $authors[$postId];

            if ($userId === null) {
                return htmlspecialchars('@'.html_entity_decode($name, ENT_QUOTES | ENT_XML1, 'UTF-8'), ENT_XML1 | ENT_NOQUOTES, 'UTF-8');
            }

            $text = htmlspecialchars('@"'.html_entity_decode($name, ENT_QUOTES | ENT_XML1, 'UTF-8').'"#'.$userId, ENT_XML1 | ENT_NOQUOTES, 'UTF-8');

            return '<USERMENTION displayname="'.$name.'" id="'.(int) $userId.'">'.$text.'</USERMENTION>';
        }, $xml) ?? $xml;
    }

    /**
     * Who the conversation holds, and how far each has read. Members of a
     * recipient group only get a row when there is a read position to keep,
     * as flarum/messages gives them one when they first read.
     *
     * Those taken out, or who left, are marked as having left, so a recipient
     * group added later doesn't bring them back. Not those a recipient group
     * still lets in, as Byōbu did: a left_at would shut them out.
     *
     * @return array<int, array{is_recipient: bool, joined_at: mixed, left_at: mixed, read_number: int, last_read_at: mixed}>
     */
    protected function members(object $discussion): array
    {
        $read = fn (Builder $query) => $query
            ->leftJoin('discussion_user', fn ($join) => $join->on('discussion_user.user_id', '=', 'users.id')->where('discussion_user.discussion_id', '=', $discussion->id))
            ->addSelect('users.id', 'users.marked_all_as_read_at', 'discussion_user.last_read_post_number', 'discussion_user.last_read_at');

        $activeRecipients = fn (Builder $query) => $query->select('user_id')->from('recipients')
            ->where('discussion_id', $discussion->id)->whereNotNull('user_id')->whereNull('removed_at');

        $inRecipientGroups = fn (Builder $query) => $query->select('user_id')->from('group_user')
            ->whereIn('group_id', fn (Builder $query) => $query->select('group_id')->from('recipients')
                ->where('discussion_id', $discussion->id)->whereNotNull('group_id')->whereNull('removed_at'));

        $recipients = $this->db->table('recipients')
            ->join('users', 'users.id', '=', 'recipients.user_id')
            ->where('recipients.discussion_id', $discussion->id)->whereNull('recipients.removed_at')
            ->select('recipients.created_at as joined_at')
            ->tap($read)
            ->get();

        $groupMembers = $this->db->table('users')
            ->whereIn('users.id', $inRecipientGroups)
            ->whereNotIn('users.id', $activeRecipients)
            ->tap($read)
            ->where(function (Builder $query) use ($discussion) {
                $query->whereNotNull('discussion_user.user_id');

                if ($discussion->last_posted_at) {
                    $query->orWhere('users.marked_all_as_read_at', '>=', $discussion->last_posted_at);
                }
            })
            ->get();

        $removed = $this->db->table('recipients')
            ->join('users', 'users.id', '=', 'recipients.user_id')
            ->where('recipients.discussion_id', $discussion->id)->whereNotNull('recipients.removed_at')
            ->whereNotIn('users.id', $activeRecipients)
            ->whereNotIn('users.id', $inRecipientGroups)
            ->select('recipients.created_at as joined_at', 'recipients.removed_at as left_at')
            ->tap($read)
            // Removed more than once, the last time counts.
            ->orderByDesc('recipients.removed_at')
            ->get();

        $members = [];

        foreach ([[true, $recipients], [false, $groupMembers], [false, $removed]] as [$isRecipient, $rows]) {
            foreach ($rows as $row) {
                $userId = (int) $row->id;

                if (isset($members[$userId])) {
                    continue;
                }

                $readNumber = (int) ($row->last_read_post_number ?? 0);
                $lastReadAt = $row->last_read_at ?? null;

                if ($row->marked_all_as_read_at && $discussion->last_posted_at && Carbon::parse($row->marked_all_as_read_at)->gte(Carbon::parse($discussion->last_posted_at))) {
                    $readNumber = PHP_INT_MAX;
                    $lastReadAt ??= $row->marked_all_as_read_at;
                }

                $members[$userId] = [
                    'is_recipient' => $isRecipient,
                    'joined_at'    => ($row->joined_at ?? null) ?? $discussion->created_at ?? Carbon::now(),
                    'left_at'      => $row->left_at ?? null,
                    'read_number'  => $readNumber,
                    'last_read_at' => $lastReadAt,
                ];
            }
        }

        ksort($members);

        return $members;
    }

    /**
     * The last message at or before the post a member had read up to.
     *
     * @param list<int> $numbers Post numbers of the messages, ascending.
     * @param list<int> $ids     Their message IDs.
     */
    protected function readUpTo(array $numbers, array $ids, int $readNumber): int
    {
        $low = 0;
        $high = count($numbers) - 1;
        $found = -1;

        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);

            if ($numbers[$middle] <= $readNumber) {
                $found = $middle;
                $low = $middle + 1;
            } else {
                $high = $middle - 1;
            }
        }

        return $found < 0 ? 0 : $ids[$found];
    }

    /**
     * @param array<int, int> $messageIds By post ID.
     */
    protected function copyLikes(array $messageIds): void
    {
        if (!$this->hasTable('post_likes')) {
            return;
        }

        foreach (array_chunk(array_keys($messageIds), 500) as $postIds) {
            $likes = $this->db->table('post_likes')->whereIn('post_id', $postIds)->get();

            foreach ($likes->chunk(500) as $chunk) {
                $this->db->table('dialog_message_likes')->insert($chunk->map(fn ($like) => [
                    'dialog_message_id' => $messageIds[$like->post_id],
                    'user_id'           => $like->user_id,
                    'created_at'        => $like->created_at ?? null,
                ])->values()->all());
            }
        }
    }

    /**
     * A reaction taken back leaves its row behind, with no reaction.
     *
     * @param array<int, int> $messageIds By post ID.
     */
    protected function copyReactions(array $messageIds): void
    {
        if (!$this->reactionsReady()) {
            return;
        }

        foreach (array_chunk(array_keys($messageIds), 500) as $postIds) {
            $reactions = $this->db->table('post_reactions')->whereIn('post_id', $postIds)->whereNotNull('reaction_id')->get();

            foreach ($reactions->chunk(500) as $chunk) {
                $this->db->table('dialog_message_reactions')->insert($chunk->map(fn ($reaction) => [
                    'dialog_message_id' => $messageIds[$reaction->post_id],
                    'user_id'           => $reaction->user_id,
                    'reaction_id'       => $reaction->reaction_id,
                    'created_at'        => $reaction->created_at ?? null,
                    'updated_at'        => $reaction->updated_at ?? null,
                ])->values()->all());
            }
        }
    }

    /**
     * fof/reactions adds its table for reactions to messages while flarum/messages is enabled.
     */
    public function reactionsReady(): bool
    {
        return $this->hasTable('post_reactions') && $this->hasTable('dialog_message_reactions');
    }

    /**
     * Only those to posts that plan() keeps.
     */
    public function reactionsToCopy(): int
    {
        if (!$this->hasTable('post_reactions')) {
            return 0;
        }

        $posts = $this->db->table('posts')->select('id')
            ->whereIn('discussion_id', $this->pending()->select('discussions.id'))
            ->where('type', 'comment')
            ->whereNull('hidden_at')
            ->where('is_private', false);

        if ($this->hasColumn('posts', 'is_approved')) {
            $posts->where('is_approved', true);
        }

        return $this->db->table('post_reactions')->whereNotNull('reaction_id')->whereIn('post_id', $posts)->count();
    }

    /**
     * What flarum/messages records when a message is posted, for what the
     * message mentions that still exists. Not posts in private discussions,
     * which nobody else in the conversation may have been able to see.
     *
     * @param array<int, int> $messageIds By post ID.
     */
    protected function recordMentions(ConversationPlan $plan, array $messageIds): void
    {
        foreach (self::MENTIONS as $tag => [$table, $column, $target]) {
            if (!$this->hasTable($table) || !$this->hasTable($target)) {
                continue;
            }

            $mentions = [];

            foreach ($plan->messages as $message) {
                if ($message['row']['type'] !== 'comment') {
                    continue;
                }

                foreach (array_unique(array_map('intval', Utils::getAttributeValues($message['row']['content'], $tag, 'id'))) as $id) {
                    $mentions[] = [$messageIds[$message['post_id']], $id];
                }
            }

            if ($mentions === []) {
                continue;
            }

            $existing = [];

            foreach (array_chunk(array_unique(array_column($mentions, 1)), 500) as $ids) {
                $query = $this->db->table($target)->whereIn("$target.id", $ids);

                if ($target === 'posts') {
                    $query->join('discussions', 'discussions.id', '=', 'posts.discussion_id')->where('discussions.is_private', false);
                }

                $existing += array_flip($query->pluck("$target.id")->map(fn ($id) => (int) $id)->all());
            }

            $rows = array_map(
                fn (array $mention) => ['dialog_message_id' => $mention[0], $column => $mention[1]],
                array_values(array_filter($mentions, fn (array $mention) => isset($existing[$mention[1]])))
            );

            foreach (array_chunk($rows, 500) as $chunk) {
                $this->db->table($table)->insert($chunk);
            }
        }
    }

    /**
     * In one pass over the notifications, by ID range: they have no index on
     * their subject, and each range only locks its own rows.
     */
    protected function deleteNotificationsAbout(Builder $discussionIds): void
    {
        $subjects = collect(Notification::getSubjectModels());
        $bySubject = [
            [$subjects->filter(fn (string $model) => is_a($model, Discussion::class, true))->keys()->all(), $discussionIds],
            [$subjects->filter(fn (string $model) => is_a($model, Post::class, true))->keys()->all(), $this->db->table('posts')->select('id')->whereIn('discussion_id', $discussionIds)],
        ];

        $from = (int) $this->db->table('notifications')->min('id') - 1;
        $max = (int) $this->db->table('notifications')->max('id');

        for (; $from < $max; $from += 10000) {
            // Separately, not under one OR, so each subquery can be a join.
            foreach ($bySubject as [$types, $subjectIds]) {
                if ($types === []) {
                    continue;
                }

                $query = fn () => $this->db->table('notifications')
                    ->where('id', '>', $from)->where('id', '<=', $from + 10000)
                    ->whereIn('type', $types)->whereIn('subject_id', $subjectIds);

                $userIds = $query()->distinct()->pluck('user_id')->map(fn ($id) => (int) $id)->all();

                if ($userIds !== []) {
                    $query()->delete();
                    Notification::forgetCachedCounts($userIds);
                }
            }
        }
    }

    /**
     * As User::refreshCommentCount(), which counts comments in private
     * discussions, without the events saving a user sends.
     *
     * @param array<int, int> $userIds
     */
    protected function recountComments(array $userIds): void
    {
        foreach (array_chunk($userIds, 500) as $chunk) {
            $counts = $this->db->table('posts')
                ->whereIn('user_id', $chunk)->where('type', 'comment')->where('is_private', false)
                ->groupBy('user_id')->selectRaw('user_id, count(*) as aggregate')
                ->pluck('aggregate', 'user_id');

            foreach ($chunk as $userId) {
                $this->db->table('users')->where('id', $userId)->update(['comment_count' => (int) ($counts[$userId] ?? 0)]);
            }
        }
    }

    protected function hasTable(string $table): bool
    {
        return $this->schema[$table] ??= $this->db->getSchemaBuilder()->hasTable($table);
    }

    protected function hasColumn(string $table, string $column): bool
    {
        return $this->schema["$table.$column"] ??= $this->db->getSchemaBuilder()->hasColumn($table, $column);
    }
}
