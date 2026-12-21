<?php

/*
 * This file is part of fof/byobu.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Byobu\Console;

use Flarum\Extension\ExtensionManager;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\Byobu\Migration\ConversationPlan;
use FoF\Byobu\Migration\Freeze;
use FoF\Byobu\Migration\MessagesMigrator;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Throwable;

class MigrateToMessagesCommand extends Command
{
    protected $signature = 'byobu:migrate-to-messages
        {--run : Freeze private discussions and copy them into flarum/messages}
        {--purge : Delete the private discussions already copied}
        {--force : Purge without asking}';

    protected $description = 'Move private discussions to flarum/messages. Without options, reports what would be copied.';

    public function handle(MessagesMigrator $migrator, Freeze $freeze, ExtensionManager $extensions, SettingsRepositoryInterface $settings, ConnectionInterface $db): int
    {
        if ($this->option('purge')) {
            return $this->purge($migrator, $freeze);
        }

        if (!$extensions->isEnabled('flarum-messages') || !$migrator->messagesReady()) {
            $this->error('Enable flarum/messages 2.1.0-beta.4 or later, and run its migrations, first: its tables are what the discussions are copied into.');

            return self::FAILURE;
        }

        return $this->option('run') ? $this->copy($migrator, $freeze) : $this->report($migrator, $freeze, $settings, $db);
    }

    protected function report(MessagesMigrator $migrator, Freeze $freeze, SettingsRepositoryInterface $settings, ConnectionInterface $db): int
    {
        $totals = $this->plan($migrator, false, fn () => null);

        $this->info('Nothing has been changed. Run with --run to copy.');
        $this->line('');
        $this->summary($totals, $migrator);

        $pending = $migrator->pending()->select('discussions.id');

        if ($db->getSchemaBuilder()->hasTable('flags')) {
            $flags = $db->table('flags')->whereIn('post_id', $db->table('posts')->select('id')->whereIn('discussion_id', $pending))->count();

            if ($flags > 0) {
                $this->warn("$flags flags on private posts are not copied: deal with them first.");
            }
        }

        if (!$migrator->reactionsReady() && ($reactions = $migrator->reactionsToCopy()) > 0) {
            $this->warn("$reactions reactions to private posts can't be copied yet, and --run refuses until they can: update fof/reactions to a version that supports flarum/messages, enable it and run its migrations, first.");
        }

        $blockers = $db->table('users')->where('blocks_byobu_pd', true)->count();

        if ($blockers > 0 && !$freeze->active()) {
            $this->line("$blockers members refuse private discussions, and will refuse new conversations in flarum/messages. There, those allowed to message users without permission can still start one with them, rather than those allowed to start private discussions with blockers.");
        }

        $unlisted = $migrator->unlistedGroupsToCopy();

        if ($unlisted->isNotEmpty()) {
            $this->line('Groups that receive private discussions but can\'t be messaged in flarum/messages: '.$unlisted->implode(', ').'. --run adds them to its recipient groups, as the copied conversations keep them.');
        }

        if (!$settings->get('flarum-messages.allow_group_names')) {
            $this->line('Conversations keep their discussion\'s title as their name, which flarum/messages shows once group names are allowed in its settings.');
        }

        $this->line('Read receipts start after the copied messages, which hides receipts on messages sent before the copy as well.');

        return self::SUCCESS;
    }

    protected function copy(MessagesMigrator $migrator, Freeze $freeze): int
    {
        // Refused before freezing: copies made without them can't take them later, and purging deletes them.
        if (!$migrator->reactionsReady() && ($reactions = $migrator->reactionsToCopy()) > 0) {
            $this->error("$reactions reactions to private posts can't be copied yet: update fof/reactions to a version that supports flarum/messages, enable it and run its migrations, first.");

            return self::FAILURE;
        }

        // Once only: by a later run, members may have changed their minds in Messages.
        if (!$freeze->active()) {
            $this->info($migrator->copyRefusals().' members who refuse private discussions now refuse new conversations.');
        }

        // Requests already past their permission check can still write; purging notices those.
        $freeze->freeze();
        $this->info('Private discussions are frozen: they can be read, but not written to.');

        // For copies an earlier, interrupted run made.
        $migrator->startReadReceiptsAfter();

        $failed = 0;

        $totals = $this->plan($migrator, true, function (ConversationPlan $plan) use ($migrator, &$failed) {
            try {
                $migrator->apply($plan);
            } catch (Throwable $e) {
                $failed++;
                $this->error("Discussion $plan->discussionId was not copied: {$e->getMessage()}");
            }
        });

        $migrator->finish();

        $this->summary($totals, $migrator);

        $added = $migrator->allowCopiedGroups();

        if ($added->isNotEmpty()) {
            $this->info('Added to the recipient groups of flarum/messages, as copied conversations have them: '.$added->implode(', ').'.');
        }

        if ($failed > 0) {
            $this->error("$failed discussions failed and were left out. Run --run again to retry them.");

            return self::FAILURE;
        }

        $this->info('Done. Private discussions stay frozen; run --purge to delete them once the copies are checked.');

        return self::SUCCESS;
    }

    protected function purge(MessagesMigrator $migrator, Freeze $freeze): int
    {
        if (!$freeze->active()) {
            $this->error('Only copied discussions are purged, and only while frozen: run --run first.');

            return self::FAILURE;
        }

        if (!$this->option('force') && !$this->confirm('Permanently delete every private discussion already copied to flarum/messages?')) {
            return self::FAILURE;
        }

        $result = $migrator->purge();

        $this->info($result['deleted'].' discussions deleted.');

        if ($result['changed']) {
            $this->warn('Kept, as they changed after being copied: '.implode(', ', $result['changed']).'.');
        }

        if ($result['missing']) {
            $this->warn('Kept, as their conversation in flarum/messages is gone or missing messages: '.implode(', ', $result['missing']).'.');
        }

        return self::SUCCESS;
    }

    /**
     * @return array{discussions: int, empty: int, messages: int, unapproved: int, hidden: int, restricted: int, replies: int, dropped: array<string, int>}
     */
    protected function plan(MessagesMigrator $migrator, bool $withMembers, callable $each): array
    {
        $totals = ['discussions' => 0, 'empty' => 0, 'messages' => 0, 'unapproved' => 0, 'hidden' => 0, 'restricted' => 0, 'replies' => 0, 'dropped' => []];

        foreach ($migrator->pending()->select('discussions.*')->lazyById(100, 'discussions.id', 'id') as $discussion) {
            $plan = $migrator->plan($discussion, $withMembers);

            if ($plan->isEmpty()) {
                $totals['empty']++;

                continue;
            }

            $totals['discussions']++;
            $totals['messages'] += count($plan->messages);
            $totals['unapproved'] += $plan->unapproved;
            $totals['hidden'] += $plan->hidden;
            $totals['restricted'] += $plan->restricted;
            $totals['replies'] += $plan->rewrittenReplies;

            foreach ($plan->dropped as $type => $count) {
                $totals['dropped'][$type] = ($totals['dropped'][$type] ?? 0) + $count;
            }

            $each($plan);
        }

        return $totals;
    }

    protected function summary(array $totals, MessagesMigrator $migrator): void
    {
        $this->line("Conversations: {$totals['discussions']}, holding {$totals['messages']} messages.");
        $this->line('Copied so far, over every run: '.$migrator->migrated().'.');

        if ($hidden = $migrator->hidden()) {
            $this->line("Hidden private discussions, left out: $hidden.");
        }

        if ($totals['empty'] > 0) {
            $this->line("Left out with nothing in them to copy: {$totals['empty']}.");
        }

        if ($totals['replies'] > 0) {
            $this->line("Replies to posts in private discussions, which become mentions of their author: {$totals['replies']}.");
        }

        if ($totals['unapproved'] > 0) {
            $this->line("Posts awaiting approval, left out: {$totals['unapproved']}.");
        }

        if ($totals['hidden'] > 0) {
            $this->line("Hidden posts, left out: {$totals['hidden']}.");
        }

        if ($totals['restricted'] > 0) {
            $this->line("Posts only some members could see, left out: {$totals['restricted']}.");
        }

        foreach ($totals['dropped'] as $type => $count) {
            $this->line("Posts of type $type, which flarum/messages has no counterpart for, left out: $count.");
        }
    }
}
