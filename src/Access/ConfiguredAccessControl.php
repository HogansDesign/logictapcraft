<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Access;

use Closure;
use LogicTapcraft\Config\LogicTapcraftConfig;

/**
 * STARTER CODE: an AccessControlInterface hard-coded from the config's `access` key, only to show how and
 * where a host plugs in its own ACL. Replace it with one that asks the host's real source.
 *
 * Levels are ordered, lowest first, and each includes those before it: a user granted the highest may
 * use every section. A user is granted one level by name (`users`); a section asks for one (`sections`).
 * A user or a section the config does not name is refused. The settings are checked when it is built,
 * however it is built: a level no user or section may name (one not in `levels`) is refused then, never
 * read as the lowest or the highest.
 *
 *   $access = $services->access(fn(): string => $currentUser->email);
 *   $access->allows($access->user(), AccessControlInterface::RULES);
 */
final class ConfiguredAccessControl implements AccessControlInterface
{
    /** @var array{levels: list<string>, users: array<string, string>, sections: array<string, string>} */
    private readonly array $access;

    /**
     * @param array<mixed> $access the config's access key, checked here as LogicTapcraftConfig::accessSettings() checks it
     * @param Closure(): string $who who is acting on this request: the host's signed-in user
     * @throws \InvalidArgumentException naming what is wrong with the settings
     */
    public function __construct(array $access, private readonly Closure $who)
    {
        $this->access = LogicTapcraftConfig::accessSettings($access);
    }

    public static function fromConfig(LogicTapcraftConfig $config, Closure $who): self
    {
        return new self($config->access ?? throw new \InvalidArgumentException('LogicTapcraft config is missing access: the levels, the users and the sections'), $who);
    }

    public function user(): string
    {
        return trim(($this->who)());
    }

    public function allows(string $user, string $section): bool
    {
        $granted = $this->access['users'][$user] ?? null;
        $needed = $this->access['sections'][$section] ?? null;
        if ($granted === null || $needed === null) {
            return false;
        }
        $levels = $this->access['levels'];
        return array_search($granted, $levels, true) >= array_search($needed, $levels, true);
    }
}
