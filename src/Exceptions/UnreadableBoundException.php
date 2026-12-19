<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Exceptions;

use RuntimeException;

/**
 * A {{ }} reference in the criteria that resolved to nothing (Values::blank: null, "", blank text, or
 * a list of only those). The rule (or sub-rule) can't be evaluated: it drops out of the set alone, and
 * engine_error names the field.
 */
final class UnreadableBoundException extends RuntimeException implements LogicTapcraftException
{
    public function __construct(public readonly string $path)
    {
        parent::__construct("This check cannot run because \"$path\" is blank. Have it set, then try again.");
    }
}
