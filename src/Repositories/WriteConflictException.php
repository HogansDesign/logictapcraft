<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Repositories;

use RuntimeException;

/**
 * A write to the rule store refused because another write reached the same Tap Rules at the same moment (MySQL: a
 * duplicate place, a deadlock, a lock wait run out), and nothing of it stored: the store rolled it back. The one
 * failure a caller may simply try again, among the rules as they now are. Any other failure (the store down, a
 * commit whose answer was lost) may or may not have stored the write, and is never retried as this one is. The
 * store's own error is its previous exception.
 */
final class WriteConflictException extends RuntimeException
{
}
