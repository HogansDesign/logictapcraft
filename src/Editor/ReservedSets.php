<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Editor;

use InvalidArgumentException;

/**
 * The reserved Tap Rules: every rule whose type or area starts the reserved prefix (LTC_, unless the config's
 * `reserved` names another) is one of LogicTapcraft's own sets, such as the demo's and the Tapcraft Sources' worked rules. The
 * Rule Editor and the rule API (the rules section) refuse to save a rule into one, change one or delete one,
 * unless the config opens them (`editable`). Nothing else is held back: the Practice Lane writes to its own store,
 * and a host's code that saves through a repository writes any. Type and area are matched exactly, as a tap
 * asks for them: `ltc_demo` does not start `LTC_`.
 */
final class ReservedSets
{
    /** The prefix the shipped sets start with, and the one used when the config names none. */
    public const string PREFIX = 'LTC_';

    /**
     * @param string $prefix what a reserved type or area starts with: text, no spaces
     * @param bool $editable whether authors may change the reserved sets after all (off: they are closed)
     * @throws InvalidArgumentException when the prefix is blank or holds a space
     */
    public function __construct(
        public readonly string $prefix = self::PREFIX,
        public readonly bool $editable = false,
    ) {
        if (preg_match('/^\S+$/Du', $prefix) !== 1) {
            throw new InvalidArgumentException('The reserved prefix is text with no spaces, such as LTC_: not ' . (json_encode($prefix, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: 'that'));
        }
    }

    /** Whether a rule of this type and area is in a reserved set: either one starts the prefix. */
    public function holds(mixed $type, mixed $area): bool
    {
        return $this->starts($type) || $this->starts($area);
    }

    /** Whether a type or an area starts the prefix. */
    public function starts(mixed $name): bool
    {
        return is_string($name) && str_starts_with($name, $this->prefix);
    }

    /** Whether authors are kept out of a rule of this type and area: it is reserved, and the sets are not opened. */
    public function closed(mixed $type, mixed $area): bool
    {
        return !$this->editable && $this->holds($type, $area);
    }

    /** @return array{prefix: string, editable: bool} what the editor is told, to caution before a save */
    public function toArray(): array
    {
        return ['prefix' => $this->prefix, 'editable' => $this->editable];
    }
}
