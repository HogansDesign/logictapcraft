<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Hits;

use RuntimeException;

/**
 * A run recorded, its hits with it, and the purge of the older runs that followed it failed: nothing of the run is
 * lost, and the next purge tries again. The store's own error is its previous exception.
 */
final class PurgeFailedException extends RuntimeException
{
}
