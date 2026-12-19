<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Exceptions;

use RuntimeException;

/**
 * A rule whose target or depends names a field that is not in the data (the source, or a field along
 * the way, isn't there). The engine can't check it: the rule (or sub-rule) drops out of the set,
 * nothing under it runs, and engine_error names the field (field_missing); the rest of the set still
 * runs. A field that is there and holds nothing is blank (BlankFieldException), not missing. Mirrors
 * LogicTapcraftMissingField in the JS engine.
 */
final class MissingFieldException extends RuntimeException implements LogicTapcraftException
{
    /** @param list<string> $paths the fields that are not in the data */
    public function __construct(public readonly array $paths)
    {
        parent::__construct('This check cannot run because "' . implode(', ', $paths) . '" is not in the data.');
    }
}
