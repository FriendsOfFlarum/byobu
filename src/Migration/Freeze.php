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

use Flarum\Settings\SettingsRepositoryInterface;

/**
 * While private discussions move to flarum/messages, none start and their
 * content and recipients stay as they were copied.
 */
class Freeze
{
    public const SETTING = 'fof-byobu.frozen';

    public function __construct(protected SettingsRepositoryInterface $settings)
    {
    }

    public function active(): bool
    {
        return (bool) $this->settings->get(self::SETTING);
    }

    /**
     * For good: nothing in Byōbu thaws them, as what was copied would no longer match.
     */
    public function freeze(): void
    {
        $this->settings->set(self::SETTING, '1');
    }
}
