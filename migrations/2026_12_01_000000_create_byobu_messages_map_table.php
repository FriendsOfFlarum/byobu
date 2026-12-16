<?php

/*
 * This file is part of fof/byobu.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

// No foreign key to dialogs: flarum/messages need not be installed.
return Migration::createTable('byobu_messages_map', function (Blueprint $table) {
    $table->unsignedInteger('discussion_id')->primary();
    $table->unsignedInteger('dialog_id')->index();
    $table->unsignedInteger('last_message_id');
    $table->unsignedInteger('message_count');
    $table->string('fingerprint', 40);
    $table->dateTime('verified_at')->nullable();
    $table->dateTime('created_at');

    $table->foreign('discussion_id')->references('id')->on('discussions')->cascadeOnDelete();
});
