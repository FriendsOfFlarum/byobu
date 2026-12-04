<?php

/*
 * This file is part of fof/byobu.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Byobu\Tests\integration;

use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

class MissingMigrationsTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-byobu');
    }

    #[Test]
    public function migrations_whose_file_is_gone_are_forgotten(): void
    {
        $db = $this->database();
        $ran = $db->table('migrations')->where('extension', 'fof-byobu')->orderBy('id')->pluck('migration')->all();

        // As flagrow/byobu's, which forums upgraded since 2017 still have.
        $db->table('migrations')->insert([
            ['migration' => '2017_01_20_000000_recipients', 'extension' => 'fof-byobu'],
            ['migration' => '2017_01_20_000000_recipients', 'extension' => 'flarum-tags'],
        ]);

        $migration = require __DIR__.'/../../migrations/2026_12_04_000000_forget_missing_migrations.php';
        $migration['up']($db->getSchemaBuilder());

        $this->assertSame($ran, $db->table('migrations')->where('extension', 'fof-byobu')->orderBy('id')->pluck('migration')->all());
        $this->assertTrue($db->table('migrations')->where('extension', 'flarum-tags')->where('migration', '2017_01_20_000000_recipients')->exists());
    }
}
