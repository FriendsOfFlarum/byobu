<?php

/*
 * This file is part of fof/byobu.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema) {
        $schema->table('recipients', function (Blueprint $table) {
            $table->integer('user_id')->unsigned()->nullable()->change();
        });
    },
    'down' => function (Builder $schema) {
        // Group recipients have no user, so user_id can't be required again:
        // a non-strict connection would set theirs to 0. Rolling back further
        // drops the recipients table anyway.
    },
];
