<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Exceptions;

use Throwable;

/**
 * An exception LogicTapcraft throws, whose message LogicTapcraft wrote: a rule refused, a field missing, a
 * source that can't be had. Its text is shown (in engine_error, to a caller) whatever the config's debug.
 * Any other Throwable is foreign (a database's, a cache's, a host's, PHP's own): its text is detail,
 * shown only with debug on (Logging\DebugGate, LogicTapcraftService::failureDetail()).
 */
interface LogicTapcraftException extends Throwable
{
}
