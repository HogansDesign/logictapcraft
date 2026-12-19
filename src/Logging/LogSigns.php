<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Logging;

use Psr\Log\InvalidArgumentException;
use Psr\Log\LogLevel;

/**
 * The road sign that marks each log level, the same in both ports: the theme's --ltc-sign-* tokens
 * (public/css/logictapcraft-theme.css), which the JS engine's DevLogger prints (public/js/DevLogger.js
 * SIGNS); a test holds all three alike. The engine logs through PSR-3 and formats nothing itself: a
 * host's log formatter calls tag() to lead each line as the DevLogger does ("⛔ ERROR").
 *
 * PSR-3 has eight levels and the DevLogger five that print to a log, so emergency and alert read as
 * CRITICAL, warning as WARN and notice as INFO. FOCUS is the DevLogger's alone (focus()), never a PSR-3
 * level.
 */
final class LogSigns
{
    /** Each level's sign, by the DevLogger's level name. */
    public const array SIGNS = [
        'CRITICAL' => '🛑',
        'ERROR' => '⛔',
        'WARN' => '⚠️',
        'INFO' => 'ℹ️',
        'DEBUG' => '🚧',
        'FOCUS' => '🚦',
    ];

    /** Each PSR-3 level, by the DevLogger's name for it. */
    public const array LEVELS = [
        LogLevel::EMERGENCY => 'CRITICAL',
        LogLevel::ALERT => 'CRITICAL',
        LogLevel::CRITICAL => 'CRITICAL',
        LogLevel::ERROR => 'ERROR',
        LogLevel::WARNING => 'WARN',
        LogLevel::NOTICE => 'INFO',
        LogLevel::INFO => 'INFO',
        LogLevel::DEBUG => 'DEBUG',
    ];

    /**
     * A PSR-3 level's sign.
     *
     * @throws InvalidArgumentException a level PSR-3 does not name
     */
    public static function sign(string $level): string
    {
        return self::SIGNS[self::name($level)];
    }

    /**
     * A PSR-3 level's sign and the DevLogger's name for it, as a DevLogger line leads: "⛔ ERROR".
     *
     * @throws InvalidArgumentException a level PSR-3 does not name
     */
    public static function tag(string $level): string
    {
        $name = self::name($level);
        return self::SIGNS[$name] . ' ' . $name;
    }

    private static function name(string $level): string
    {
        return self::LEVELS[$level] ?? throw new InvalidArgumentException(sprintf('Unknown log level %s: the levels are PSR-3\'s (%s).',
            json_encode($level, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), implode(', ', array_keys(self::LEVELS))));
    }
}
