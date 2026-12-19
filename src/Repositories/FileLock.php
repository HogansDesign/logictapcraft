<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Repositories;

use Closure;
use RuntimeException;

/**
 * The lock a file store takes around each call (JsonFileRuleRepository, JsonFilePracticeDataRepository):
 * the operating system's advisory lock (flock) on a file beside the store, <file>.lock, shared to read and
 * exclusive to write. A refusal leaves nothing open: the lock file is closed before it is reported.
 *
 * The lock is held only while its handle is open. It is released when the call releases it, and by the
 * operating system when the process ends, however it ends (finished, crashed, killed), so a lock left
 * behind by a request that died never blocks the next one; there is nothing to clear. The .lock file
 * itself holds nothing: it stays beside the store, harmless, and deleting it is safe whenever no request
 * is in a call.
 */
final class FileLock
{
    /**
     * The lock on $lockFile, held: shared, or exclusive when the call $writes. Waits while another
     * call holds it the other way.
     *
     * @param string $what the store, as its refusal names it ("The rule store")
     * @param (Closure(resource, int): bool)|null $flock takes the lock: PHP's flock(), or a test's
     * @return resource the lock, for release()
     * @throws RuntimeException naming the lock file, the file closed, when the lock can't be taken
     */
    public static function take(string $lockFile, bool $writes, string $what, ?Closure $flock = null): mixed
    {
        $handle = fopen($lockFile, 'c');
        if ($handle === false) {
            throw new RuntimeException("$what could not be locked: $lockFile");
        }
        if (!($flock ?? flock(...))($handle, $writes ? LOCK_EX : LOCK_SH)) {
            fclose($handle);
            throw new RuntimeException("$what could not be locked: $lockFile");
        }
        return $handle;
    }

    /**
     * Releases a lock take() gave, and closes its file.
     *
     * @param resource $lock
     */
    public static function release(mixed $lock): void
    {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
