# Byōbu by FriendsOfFlarum

[![MIT license](https://img.shields.io/badge/license-MIT-blue.svg)](https://github.com/FriendsOfFlarum/byobu/blob/master/LICENSE)
[![Latest Stable Version](https://img.shields.io/packagist/v/fof/byobu.svg)](https://packagist.org/packages/fof/byobu)
[![Total Downloads](https://img.shields.io/packagist/dt/fof/byobu.svg)](https://packagist.org/packages/fof/byobu)
[![Donate](https://img.shields.io/badge/opencollective-support-blue.svg)](https://opencollective.com/fof)

Private discussions for your forum. Allows you to select specific recipients for your discussions.

## Goals

- Create discussions only specific users or groups can participate in.
- Force new posts in these private discussions to show real-time.

## Installation
```php
composer require fof/byobu:"*"
```

## Updating
```php
composer update fof/byobu
php flarum migrate
php flarum cache:clear
```

## Configuration

Enable the extension under the extensions tab in the admin area.

Make sure you configure the private discussions permission on the Admin Permissions tab to your needs;

- Create private discussions with users
- Create private discussions with groups
- Create private discussions with blockers
- Edit recipient users of private discussions
- Edit recipient groups of private discussions

## Notifications

Browser alert and email notifications are available for `user` recipients of private discussions for:

- Private discussion started
- Private discussion replied
- User added to private discussion
- User left the private discussion

Notifications for `group` recipients are available for:

- Private discussion started
- Private discussion replied

(More notification types are planned for `groups` soon)

## Moving to Flarum Messages

Flarum 2.1 ships [Messages](https://docs.flarum.org/extensions/messages), private conversations built into Flarum. Byōbu can copy its private discussions there, after which they stay readable in Byōbu but can no longer be written to.

Enable Messages (2.1 or later) and run `php flarum migrate` first. Then, from the forum's directory:

```sh
php flarum byobu:migrate-to-messages
```

This only reports what would be copied, what will be left out and why, and anything to set up in Messages first. Nothing is changed.

```sh
php flarum byobu:migrate-to-messages --run
```

This copies them. Before copying anything, it freezes private discussions **for good**:

- nobody, admins included, can start, reply to, edit, rename, hide, approve, like or react to anything in them, or clear reactions;
- their recipients can't change, and nobody can leave or make them public;
- the private discussions page points members to Messages.

Each private discussion becomes a group conversation in Messages, named after its title (Messages shows names once **Allow group names** is on in its settings). Its recipients, recipient groups, replies, edits, likes, reactions (from a version of `fof/reactions` that supports Messages: `--run` refuses until then), mentions and how far each member had read all carry over, as do the notices of recipients being added, removed or leaving. Those removed, or who left, stay out, unless a recipient group still lets them in. Replies to a post in a private discussion become mentions of that post's author, or plain text if their account is gone, as purging deletes the post. Whoever started the discussion, if still among its recipients, starts the conversation. In Messages, that lets them take people (other than administrators) and recipient groups out, and, if they may start conversations, bring back those who left or were taken out. Members are not notified or emailed about anything copied.

Messages only lets members address the recipient groups chosen in its settings. Each group the copied conversations have is added to them, so one taken out of a conversation can be brought back; who may message groups at all is still Messages' own permission.

Members who refuse private discussions refuse new conversations in Messages, and Byōbu's setting for it is hidden. There, members allowed to message users without permission can still start one with them, rather than those allowed to start private discussions with blockers.

Left out, and counted in the report:

- hidden private discussions, and hidden or unapproved posts, which Messages would show to everyone in the conversation;
- notices that Messages has no counterpart for, such as a discussion being locked;
- flags.

Read receipts in Messages start after the copied messages, as Byōbu never showed who had read what. Receipts on messages sent in Messages before the copy stop showing too.

Running `--run` again copies only what hasn't been copied yet, so an interrupted run can simply be repeated.

```sh
php flarum byobu:migrate-to-messages --purge
```

Once you have checked the copies, this permanently deletes the private discussions that were copied, with their posts and notifications. A discussion is kept if its conversation in Messages is gone or missing messages, or if it changed after it was copied. Discussions with reactions that Byōbu 2.1.1 copied, before reactions were copied, count as changed and are kept.

## Support our work

We prefer to keep our work available to everyone.
In order to do so we rely on voluntary contributions on [OpenCollective](https://opencollective.com/fof).

## Links

- [Discuss](https://discuss.flarum.org/d/4762)
- [GitHub](https://github.com/FriendsOfFlarum/byobu)
- [Issues](https://github.com/FriendsOfFlarum/byobu/issues)
- [Packagist](https://packagist.org/packages/fof/byobu)

An extension by FriendsOfFlarum.
