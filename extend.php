<?php

/*
 * This file is part of fof/byobu.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Byobu;

use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource;
use Flarum\Api\Schema;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Search\DiscussionSearcher;
use Flarum\Extend;
use Flarum\Extension\ExtensionManager;
use Flarum\Flags\Api\Resource\FlagResource;
use Flarum\Group\Group;
use Flarum\Mcp\Capability\McpContext;
use Flarum\Mcp\Extend\Mcp;
use Flarum\Post\Event\Saving as PostSaving;
use Flarum\Post\Post;
use Flarum\User\Event\Saving as UserSaving;
use Flarum\User\Search\UserSearcher;
use Flarum\User\User;
use FoF\Byobu\Mcp\PrivateDiscussionInstructions;
use FoF\Byobu\Mcp\RecipientArguments;
use FoF\Split\Events\DiscussionWasSplit;
use Illuminate\Support\Arr;

return [
    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js'),

    (new Extend\Frontend('forum'))
        ->route('/private', 'byobuPrivate', Content\PrivateDiscussionsPage::class)
        ->route('/private/composer', 'byobuPrivateComposer')
        ->css(__DIR__.'/resources/less/forum/extension.less')
        ->js(__DIR__.'/js/dist/forum.js')
        ->jsDirectory(__DIR__.'/js/dist/forum'),

    new Extend\Locales(__DIR__.'/resources/locale'),

    (new Extend\Model(Discussion::class))
        ->cast('isByobu', 'boolean')
        ->relationship('recipientUsers', function ($discussion) {
            return $discussion->belongsToMany(User::class, 'recipients')
                ->wherePivot('removed_at', null);
        })
        ->relationship('oldRecipientUsers', function ($discussion) {
            return $discussion->belongsToMany(User::class, 'recipients')
                ->wherePivot('removed_at', '!=', null);
        })
        ->relationship('recipientGroups', function ($discussion) {
            return $discussion->belongsToMany(Group::class, 'recipients')
                ->wherePivot('removed_at', null);
        })
        ->relationship('oldRecipientGroups', function ($discussion) {
            return $discussion->belongsToMany(Group::class, 'recipients')
                ->wherePivot('removed_at', '!=', null);
        })
        // Whether a discussion has recipients at all. Not an API relationship,
        // so the API loads it whole: recipientUsers and recipientGroups are
        // loaded scoped to what the actor may see, which leaves out hidden groups.
        ->relationship('activeRecipients', function ($discussion) {
            return $discussion->hasMany(Recipient::class)->whereNull('removed_at');
        }),

    (new Extend\Model(User::class))
        ->cast('blocks_byobu_pd', 'boolean')
        ->relationship('privateDiscussions', function ($user) {
            return $user->belongsToMany(Discussion::class, 'recipients')
                ->wherePivot('removed_at', null);
        }),

    (new Extend\Model(Group::class))
        ->relationship('privateDiscussions', function ($group) {
            return $group->belongsToMany(Discussion::class, 'recipients')
                ->wherePivot('removed_at', null);
        }),

    (new Extend\ApiResource(Resource\DiscussionResource::class))
        ->fields(Api\DiscussionResourceFields::class)
        ->endpoint([Endpoint\Show::class, Endpoint\Create::class, Endpoint\Index::class], function (Endpoint\Show|Endpoint\Create|Endpoint\Index $endpoint) {
            return $endpoint
                ->addDefaultInclude(['recipientUsers', 'recipientGroups'])
                // Serialising a user can ask whether it is an admin, which reads its groups.
                ->eagerLoad(['recipientUsers', 'recipientUsers.groups', 'recipientGroups', 'activeRecipients']);
        })
        ->endpoint(Endpoint\Create::class, function (Endpoint\Create $endpoint) {
            // Strip the tags relationship from the request body before field validation runs,
            // when the request includes byobu recipient relationships. This prevents
            // flarum/tags from requiring a tag on private discussion creation, and avoids
            // a 403 from assertFieldsWritable (tags is made non-writable for byobu requests,
            // so sending tags in the payload would be rejected).
            return $endpoint->before(function (Context $context) {
                $parsedBody = $context->request->getParsedBody();

                $hasRecipients = !empty(Arr::get($parsedBody, 'data.relationships.recipientUsers.data'))
                    || !empty(Arr::get($parsedBody, 'data.relationships.recipientGroups.data'));

                if ($hasRecipients && isset($parsedBody['data']['relationships']['tags'])) {
                    unset($parsedBody['data']['relationships']['tags']);
                    $context->request = $context->request->withParsedBody($parsedBody);
                }
            });
        }),

    // Discussions included by other resources need their recipients to tell
    // whether they are private, like those the endpoints above list.
    (new Extend\ApiResource(Resource\PostResource::class))
        ->endpoint(Endpoint\Index::class, function (Endpoint\Index $endpoint) {
            return $endpoint->eagerLoadWhenIncluded(['discussion' => ['discussion.activeRecipients']])
                // FrozenPostPolicy asks it of every post's discussion, included or not.
                ->eagerLoad(fn () => resolve(Migration\Freeze::class)->active() ? ['discussion.activeRecipients'] : []);
        }),

    (new Extend\ApiResource(Resource\NotificationResource::class))
        ->endpoint(Endpoint\Index::class, function (Endpoint\Index $endpoint) {
            return $endpoint->beforeSerialization(resolve(Api\LoadNotificationSubjectRecipients::class)(...));
        }),

    (new Extend\Conditional())
        ->whenExtensionEnabled('flarum-flags', fn () => [
            (new Extend\ApiResource(FlagResource::class))
                ->endpoint(Endpoint\Index::class, function (Endpoint\Index $endpoint) {
                    return $endpoint->eagerLoadWhenIncluded(['post.discussion' => ['post.discussion.activeRecipients']])
                        // FrozenPostPolicy asks it of every included post's discussion.
                        ->eagerLoad(fn (array $included) => in_array('post', $included, true) && resolve(Migration\Freeze::class)->active() ? ['post.discussion.activeRecipients'] : []);
                }),
        ])
        ->whenExtensionEnabled('flarum-mcp', fn () => [
            (new Mcp())
                ->extendTool(
                    'start_discussion',
                    schema: RecipientArguments::startSchema(...),
                    handler: fn (array $arguments, array $body, McpContext $context) => resolve(RecipientArguments::class)->startHandler($arguments, $body, $context)
                )
                ->extendTool('search_discussions', schema: RecipientArguments::searchSchema(...), handler: RecipientArguments::searchHandler(...))
                // Both show a private discussion's whole history: content an assistant reads must not trigger that.
                ->denyWriteFields('discussions', ['public'], ['recipientUsers', 'recipientGroups'])
                ->instructions(fn (McpContext $context) => resolve(PrivateDiscussionInstructions::class)($context))
                ->ability('discussion.startPrivateDiscussionWithUsers', 'Start private discussions with members')
                ->ability('discussion.startPrivateDiscussionWithGroups', 'Start private discussions with groups'),
        ])
        ->when(fn (ExtensionManager $extensions) => $extensions->isEnabled('flarum-mcp') && $extensions->isEnabled('flarum-flags'), fn () => [
            (new Mcp())
                ->ability('user.viewPrivateDiscussionsWhenFlagged', 'See private discussions with flagged posts'),
        ]),

    (new Extend\ApiResource(Resource\ForumResource::class))
        ->fields(Api\ForumResourceFields::class),

    (new Extend\ApiResource(Resource\UserResource::class))
        ->fields(fn () => [
            Schema\Boolean::make('blocksPd')
                ->property('blocks_byobu_pd')
                ->description('Whether this member refuses private discussions from those not allowed to override it.')
                ->writable(fn (User $user, Context $context) => $context->getActor()->is($user)),
            Schema\Relationship\ToMany::make('privateDiscussions')
                ->type('discussions')
                ->visible(fn (User $user, Context $context) => $context->getActor()->is($user)),
        ]),

    (new Extend\View())
        ->namespace('fof-byobu', __DIR__.'/resources/views'),

    (new Extend\Policy())
        ->modelPolicy(Discussion::class, Access\DiscussionPolicy::class)
        ->modelPolicy(Discussion::class, Access\FrozenDiscussionPolicy::class)
        ->modelPolicy(Post::class, Access\FrozenPostPolicy::class)
        ->globalPolicy(Access\FrozenGlobalPolicy::class),

    (new Extend\ModelVisibility(Discussion::class))
        ->scope(Access\ScopeDiscussionVisibility::class, 'viewPrivate'),

    (new Extend\Post())
        ->type(Posts\RecipientLeft::class)
        ->type(Posts\RecipientsModified::class)
        ->type(Posts\MadePublic::class),

    (new Extend\Notification())
        ->type(Notifications\DiscussionCreatedBlueprint::class, ['alert', 'email'])
        ->type(Notifications\DiscussionRepliedBlueprint::class, ['alert', 'email'])
        ->type(Notifications\DiscussionRecipientRemovedBlueprint::class, ['alert', 'email'])
        ->type(Notifications\DiscussionAddedBlueprint::class, ['alert', 'email'])
        ->type(Notifications\DiscussionMadePublicBlueprint::class, ['alert']),

    (new Extend\Event())
        ->listen(PostSaving::class, Listeners\IgnoreApprovals::class)
        ->listen(UserSaving::class, Listeners\SaveUserPreferences::class)
        ->listen(DiscussionWasSplit::class, Listeners\AddRecipientsToSplitDiscussion::class)
        ->subscribe(Listeners\CreatePostWhenRecipientsChanged::class)
        ->subscribe(Listeners\QueueNotificationJobs::class)
        ->subscribe(Listeners\AllRecipientsLeftHandler::class),

    (new Extend\ServiceProvider())
        ->register(Provider\ByobuProvider::class),

    (new Extend\Console())
        ->command(Console\MigrateToMessagesCommand::class),

    (new Extend\ModelPrivate(Discussion::class))
        ->checker(Listeners\GetModelIsPrivate::class),

    (new Extend\Settings())
        // we have to use the callback here, else we risk returning empty values instead of the defaults.
        // see https://github.com/flarum/core/issues/3209
        ->serializeToForum('byobu.icon-badge', 'fof-byobu.icon-badge', function ($value): string {
            return empty($value) ? 'far fa-map' : $value;
        })
        ->serializeToForum('byobu.icon-postAction', 'fof-byobu.icon-postAction', function ($value): string {
            return empty($value) ? 'far fa-map' : $value;
        })
        ->default('fof-byobu.delete_on_last_recipient_left', false)
        ->default('fof-byobu.makePublic', false)
        ->default('fof-byobu.hide_from_all_discussions_page', false)
        ->default('fof-byobu.icon-badge', 'far fa-map')
        ->default('fof-byobu.icon-postAction', 'far fa-map')
        ->default(Migration\Freeze::SETTING, false)
        ->serializeToForum('byobuFrozen', Migration\Freeze::SETTING, 'boolval'),

    (new Extend\Middleware('forum'))
        ->add(Middleware\GuestAccessToPrivateRoutePrevention::class),

    (new Extend\SearchDriver(\Flarum\Search\Database\DatabaseSearchDriver::class))
        ->addFilter(DiscussionSearcher::class, Filters\Discussion\ByobuFilter::class)
        ->addFilter(DiscussionSearcher::class, Filters\Discussion\PrivacyFilter::class)
        ->addMutator(DiscussionSearcher::class, Filters\Discussion\HidePrivateDiscussionsFromAllDiscussionsPage::class)
        ->addFilter(UserSearcher::class, Filters\User\AllowsPdFilter::class),
];
