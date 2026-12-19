<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Logging;

use Psr\Log\LogLevel;
use Stringable;
use Throwable;

/**
 * What one run logged, kept to be answered with it: the Practice Lane's Run it shows the PHP engine's lines
 * beside the browser's. A DebugGate given one (DebugGate::withRun()) keeps each line here exactly as it gives
 * it to the host's logger, at the levels asked: with debug off no DEBUG line, an error its class alone and the
 * `debug` key gone (a line's detail can hold a host, a table or a secret); with debug on, every line whole. Levels are named as the JavaScript DevLogger
 * names them; PSR-3's are read into them (emergency, alert and critical are CRITICAL; notice is INFO).
 */
final class RunLog
{
    /** The levels a run's log can ask for, in the DevLogger's names and order. */
    public const array LEVELS = ['CRITICAL', 'ERROR', 'WARN', 'INFO', 'DEBUG'];

    /** What Run it records when it asks for nothing else: CRITICAL to INFO, as the browser's Log does. */
    public const array DEFAULT = ['CRITICAL', 'ERROR', 'WARN', 'INFO'];

    /** Each PSR-3 level, as the DevLogger names it. */
    private const array NAMES = [
        LogLevel::EMERGENCY => 'CRITICAL', LogLevel::ALERT => 'CRITICAL', LogLevel::CRITICAL => 'CRITICAL',
        LogLevel::ERROR => 'ERROR', LogLevel::WARNING => 'WARN', LogLevel::NOTICE => 'INFO',
        LogLevel::INFO => 'INFO', LogLevel::DEBUG => 'DEBUG',
    ];

    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    private array $lines = [];

    /** @param list<string> $levels the levels to keep, from LEVELS */
    public function __construct(private readonly array $levels = self::DEFAULT)
    {
    }

    /**
     * The levels a request asked for, or why they can't be read: [levels, null] or [null, problem]. Absent
     * (null) is DEFAULT; a list of LEVELS' names, each once, is that list in LEVELS' order.
     *
     * @return array{0: ?list<string>, 1: ?string}
     */
    public static function levelsFrom(mixed $given): array
    {
        if ($given === null) {
            return [self::DEFAULT, null];
        }
        if (!is_array($given) || !array_is_list($given) || array_filter($given, static fn(mixed $l): bool => !in_array($l, self::LEVELS, true)) !== []
            || count(array_unique($given)) !== count($given)) {
            return [null, 'log_levels is a list of levels, each once: ' . implode(', ', self::LEVELS) . '.'];
        }
        return [array_values(array_filter(self::LEVELS, static fn(string $l): bool => in_array($l, $given, true))), null];
    }

    /**
     * One line, as the gate passes it on (its context already as debug lets it go): kept when its level is
     * asked for, its context made JSON (an error its class and message, any other object its class).
     *
     * @param array<mixed> $context
     */
    public function record(mixed $level, string|Stringable $message, array $context): void
    {
        $name = is_string($level) ? (self::NAMES[$level] ?? null) : null;
        if ($name === null || !in_array($name, $this->levels, true)) {
            return;
        }
        $this->lines[] = ['level' => $name, 'message' => (string) $message, 'context' => self::json($context)];
    }

    /** @return list<array{level: string, message: string, context: array<mixed>}> what was kept, in order */
    public function lines(): array
    {
        return $this->lines;
    }

    /** A context as JSON carries it: arrays and plain objects as they are, an error as its class and message, any other object its class. */
    private static function json(mixed $value): mixed
    {
        if ($value instanceof Throwable) {
            return ['class' => $value::class, 'message' => $value->getMessage()];
        }
        if ($value instanceof \stdClass) {
            $out = new \stdClass();
            foreach (get_object_vars($value) as $key => $field) {
                $out->$key = self::json($field);
            }
            return $out;
        }
        if (is_object($value)) {
            return $value::class;
        }
        if (is_array($value)) {
            return array_map(self::json(...), $value);
        }
        return is_float($value) && !is_finite($value) ? (string) $value : $value;
    }
}
