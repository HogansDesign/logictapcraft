<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Exceptions;

use InvalidArgumentException;

/** A cache key MemoryCache and FileCache do not accept: PSR-16's invalid-argument exception. */
final class CacheKeyException extends InvalidArgumentException implements \Psr\SimpleCache\InvalidArgumentException, LogicTapcraftException
{
    /**
     * $key, when it is one PSR-16 requires every cache to accept: text, 1 to 64 of A-Z, a-z, 0-9, _ and .
     * Anything else (a number among getMultiple()'s keys too) is refused with this exception, never a
     * TypeError.
     *
     * @throws self
     */
    public static function legal(mixed $key): string
    {
        if (!is_string($key) || preg_match('/^[A-Za-z0-9_.]{1,64}$/D', $key) !== 1) {
            throw self::invalid($key);
        }
        return $key;
    }

    public static function invalid(mixed $key): self
    {
        $shown = $key === null || is_scalar($key)
            ? json_encode($key, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
            : get_debug_type($key);
        return new self('A cache key is 1 to 64 of A-Z, a-z, 0-9, _ and . (PSR-16): given ' . $shown);
    }
}
