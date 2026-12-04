<?php

/*
 * This file is part of fof/byobu.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Builder;

// Forums upgraded since flagrow/byobu still list its migrations, whose files are
// gone. Rolling back on uninstalling stops at the first one, so they are forgotten.
return [
    'up' => function (Builder $schema) {
        $migrations = $schema->getConnection()->table('migrations')->where('extension', 'fof-byobu');

        $missing = (clone $migrations)->pluck('migration')
            ->reject(fn (string $migration) => file_exists(__DIR__."/$migration.php"))
            ->all();

        if ($missing) {
            $migrations->whereIn('migration', $missing)->delete();
        }
    },
    'down' => function (Builder $schema) {
        // Nothing to bring back.
    },
];
