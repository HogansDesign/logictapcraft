<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Exceptions;

use RuntimeException;

/**
 * A rule whose target or depends names a field that is in the data but holds nothing (null, "", blank
 * text, [] or a list of only nothing, as Values::blank reads it). The operator has nothing to judge,
 * so the rule (or sub-rule) drops out of the set, nothing under it runs, and engine_error names the
 * field (field_blank); the rest of the set still runs. Mirrors LogicTapcraftBlankField in the JS engine.
 */
final class BlankFieldException extends RuntimeException implements LogicTapcraftException
{
    /** @param list<string> $paths the fields that hold nothing */
    public function __construct(public readonly array $paths)
    {
        parent::__construct('This check cannot run because "' . implode(', ', $paths) . '" is blank. Have it set, then try again.');
    }
}
