<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\DataSources;

use DateInterval;
use InvalidArgumentException;
use LogicTapcraft\Exceptions\CacheKeyException;
use LogicTapcraft\Repositories\FileLock;
use Psr\SimpleCache\CacheInterface;
use stdClass;
use Throwable;

/**
 * A PSR-16 cache kept as files in a folder you name: it outlives a request, and every process on the machine
 * that names the folder shares it, with no server to run. For one machine, or a disk its servers share.
 *
 * Keep the folder where the web server never serves it, and let only your app and its timer write there:
 * whoever writes there changes what the rules read.
 *
 * A key is the one MemoryCache takes; any other is refused with a CacheKeyException. A TTL of null keeps a value
 * until it is deleted; 0 or less deletes it. A value is null, a scalar, an array or a stdClass, nested as you
 * like; for anything else, or when the disk refuses, set() answers false.
 *
 * An entry is one file, named by a hash of its key: its expiry on the first line, then the value as serialize()
 * writes it. It is written whole beside its place and renamed into it, so a reader finds the old entry or the new
 * one, never half of one. A file that isn't an entry is a miss. A hit takes no lock; a rename, and the removal of
 * an entry that ran out, take one, so a removal never takes the fresh entry written meanwhile. Entries nobody asks
 * for again are swept by a set(), at most once in SWEEP_EVERY seconds.
 */
final class FileCache implements CacheInterface
{
    use ManyKeys;

    /** Seconds between two sweeps of what ran out; a write left unfinished this long ago is swept too. */
    public const int SWEEP_EVERY = 3600;

    private const string PREFIX = 'logictapcraft_cache_';
    private const string ENTRY = '.entry';
    private const string UNFINISHED = '.tmp';
    private const string HEADER = '/\Alogictapcraft-cache (never|\d+\.\d{6})\n/D';

    /** The deepest a value may nest. */
    private const int MAX_DEPTH = 200;

    private readonly string $folder;

    /**
     * @param string $folder a folder that exists; it is never made for you, so a mistyped one is found at once
     * @param (callable(): float)|null $clock seconds since the epoch (for tests); defaults to microtime
     */
    public function __construct(string $folder, private readonly mixed $clock = null)
    {
        $real = $folder === '' ? false : realpath($folder);
        if ($real === false || !is_dir($real)) {
            throw new InvalidArgumentException("A FileCache needs a folder that exists: given \"$folder\"");
        }
        $this->folder = $real;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $entry = $this->read($key);
        return $entry === null ? $default : $entry[0];
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        $file = $this->file($key);
        $seconds = self::seconds($ttl);
        if ($seconds !== null && $seconds <= 0) {
            return $this->delete($key);
        }
        if (!self::keepable($value)) {
            return false;
        }
        $expires = $seconds === null ? 'never' : sprintf('%.6F', $this->now() + $seconds);
        $text = "logictapcraft-cache $expires\n" . serialize($value);
        $temp = $this->folder . '/' . self::PREFIX . bin2hex(random_bytes(8)) . self::UNFINISHED;
        // Silenced here and below: a disk that refuses is answered false, as PSR-16 says.
        if (@file_put_contents($temp, $text) !== strlen($text)) {
            @unlink($temp);
            return false;
        }
        $kept = $this->locked(function () use ($temp, $file): bool {
            $this->sweep();
            return @rename($temp, $file);
        });
        if (!$kept) {
            @unlink($temp);
        }
        return $kept;
    }

    public function delete(string $key): bool
    {
        return self::remove($this->file($key));
    }

    /** Deletes every entry, and nothing else the folder holds. */
    public function clear(): bool
    {
        $all = true;
        foreach ($this->files(self::ENTRY) as $file) {
            $all = self::remove($file) && $all;
        }
        return $all;
    }

    public function has(string $key): bool
    {
        return $this->read($key) !== null;
    }

    /** @return array{mixed}|null the value, boxed (a kept null is a value), or null for a miss */
    private function read(string $key): ?array
    {
        $file = $this->file($key);
        $text = @file_get_contents($file);
        if ($text === false) {
            // On some shared disks (Docker Desktop's, say) a file being replaced is gone for a moment: look again
            // when no rename is under way, so an entry that is there is never a miss.
            $this->locked(static function () use ($file, &$text): bool {
                $text = @file_get_contents($file);
                return $text !== false;
            }, writes: false);
        }
        if ($text === false) {
            return null;
        }
        if ($this->ranOut($text)) {
            $this->locked(fn(): bool => $this->removeIfRanOut($file));
            return null;
        }
        if (preg_match(self::HEADER, $text, $header) !== 1) {
            return null;
        }
        $body = substr($text, strlen($header[0]));
        $value = @unserialize($body, ['allowed_classes' => [stdClass::class]]);
        if (($value === false && $body !== serialize(false)) || !self::keepable($value)) {
            return null;
        }
        return [$value];
    }

    /** Whether $text opens as an entry does, and its time is past. */
    private function ranOut(string $text): bool
    {
        return preg_match(self::HEADER, $text, $header) === 1 && $header[1] !== 'never' && $this->now() >= (float) $header[1];
    }

    /** Under the lock: read again, since a fresh entry may have taken the place of the one that ran out. */
    private function removeIfRanOut(string $file): bool
    {
        $opening = @file_get_contents($file, length: 64);
        return $opening !== false && $this->ranOut($opening) && self::remove($file);
    }

    /** Under the lock: removes what ran out and what was never finished, when the last sweep is old enough. */
    private function sweep(): void
    {
        $marker = $this->folder . '/' . self::PREFIX . 'swept';
        clearstatcache(true, $marker);
        $now = (int) $this->now();
        if (is_file($marker) && $now - (int) @filemtime($marker) < self::SWEEP_EVERY) {
            return;
        }
        if (!@touch($marker, $now)) {
            return;
        }
        foreach ($this->files(self::ENTRY) as $file) {
            $this->removeIfRanOut($file);
        }
        foreach ($this->files(self::UNFINISHED) as $file) {
            $written = @filemtime($file);
            if ($written !== false && $now - $written >= self::SWEEP_EVERY) {
                self::remove($file);
            }
        }
    }

    /**
     * @param callable(): bool $then what to do while no other process renames or removes; false when the lock can't be taken
     * @param bool $writes false to share the lock with other readers
     */
    private function locked(callable $then, bool $writes = true): bool
    {
        try {
            $lock = @FileLock::take($this->folder . '/' . self::PREFIX . 'lock', $writes, 'The file cache');
        } catch (Throwable) {
            return false;
        }
        try {
            return $then();
        } finally {
            FileLock::release($lock);
        }
    }

    /** Whether the file is gone: true when there was none. */
    private static function remove(string $file): bool
    {
        if (@unlink($file)) {
            return true;
        }
        clearstatcache(true, $file);
        return !file_exists($file);
    }

    /** @return list<string> this cache's own files with that ending */
    private function files(string $ending): array
    {
        $files = [];
        foreach (@scandir($this->folder) ?: [] as $name) {
            if (str_starts_with($name, self::PREFIX) && str_ends_with($name, $ending)) {
                $files[] = $this->folder . '/' . $name;
            }
        }
        return $files;
    }

    /** A hash of the key: a key never makes a path, and two that differ only in case stay apart on any disk. */
    private function file(string $key): string
    {
        return $this->folder . '/' . self::PREFIX . hash('sha256', CacheKeyException::legal($key)) . self::ENTRY;
    }

    /**
     * Whether $value reads back as it was: null, scalars, arrays and stdClass alone, all the way down. An object
     * met again is not walked again, so one that holds itself ends.
     *
     * @param array<int, true> $seen
     */
    private static function keepable(mixed $value, int $depth = 0, array &$seen = []): bool
    {
        if ($value === null || is_scalar($value)) {
            return true;
        }
        if ($depth >= self::MAX_DEPTH) {
            return false;
        }
        if (is_object($value)) {
            if ($value::class !== stdClass::class) {
                return false;
            }
            if (isset($seen[spl_object_id($value)])) {
                return true;
            }
            $seen[spl_object_id($value)] = true;
            $value = get_object_vars($value);
        }
        if (!is_array($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (!self::keepable($item, $depth + 1, $seen)) {
                return false;
            }
        }
        return true;
    }

    private function now(): float
    {
        return $this->clock !== null ? (float) ($this->clock)() : microtime(true);
    }
}
