<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Logging;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use stdClass;
use Stringable;
use Throwable;

/**
 * The config's debug switch, in front of the host's PSR-3 logger: what LogicTapcraft logs through
 * (Config\Services::logger()).
 *
 * Debug on: every line passes to the host's logger as it is.
 * Debug off: a DEBUG line is dropped, and every other line keeps its fixed text and its names, but not
 * its detail: a Throwable anywhere in the context becomes its class alone (PDOException, never its
 * message, trace or cause, which may hold a host, a table or a secret), and the context's `debug` key
 * (what a line offers only for debugging: a cache key, a value) is removed. The lines themselves are the
 * same either way.
 */
final class DebugGate implements LoggerInterface
{
    /** The context key whose entries a line keeps only with debug on. */
    public const string DETAIL = 'debug';

    /**
     * @param RunLog|null $run where a run's lines are kept as well, to answer with it (withRun()); none by default
     */
    public function __construct(private readonly LoggerInterface $logger, public readonly bool $debug, private readonly ?RunLog $run = null)
    {
    }

    /**
     * This gate, its lines also kept in $run, exactly as the host's logger is given them, at the levels $run
     * asks for: with debug off, no DEBUG line, an error its class alone and the `debug` key gone, since a
     * line's detail can hold a host, a table or a secret; with debug on, every line whole.
     */
    public function withRun(RunLog $run): self
    {
        return new self($this->logger, $this->debug, $run);
    }

    public function emergency(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::EMERGENCY, $message, $context);
    }

    public function alert(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::ALERT, $message, $context);
    }

    public function critical(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::CRITICAL, $message, $context);
    }

    public function error(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::ERROR, $message, $context);
    }

    public function warning(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::WARNING, $message, $context);
    }

    public function notice(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::NOTICE, $message, $context);
    }

    public function info(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::INFO, $message, $context);
    }

    public function debug(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::DEBUG, $message, $context);
    }

    /** The caller's own message, passed on as it is: the gate decides only what of the context goes with it. */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        if ($this->debug) {
            $this->run?->record($level, $message, $context);
            $this->logger->log($level, $message, $context);
            return;
        }
        if ($level === LogLevel::DEBUG) {
            return;
        }
        $plain = self::plain($context);
        $this->run?->record($level, $message, $plain);
        $this->logger->log($level, $message, $plain);
    }

    /**
     * A logger as the engine and the controllers log through it: a gate as it is, and any other (the
     * host's own, handed in directly rather than through Config\Services::logger()) behind a gate with
     * debug off, so no DEBUG line and no detail reaches it unless the config's debug says so.
     */
    public static function gate(LoggerInterface $logger): self
    {
        return $logger instanceof self ? $logger : new self($logger, false);
    }

    /**
     * Whether $logger is a gate with debug on: how the engine and the controllers know the config's
     * debug. Any other logger (none, or the host's own handed in directly) is debug off.
     */
    public static function on(?LoggerInterface $logger): bool
    {
        return $logger instanceof self && $logger->debug;
    }

    /**
     * What an answer may add about a failure: its message as `detail` with debug on, nothing with it
     * off. For a 500's body, whose own text is fixed.
     *
     * @return array{detail?: string}
     */
    public static function detail(?LoggerInterface $logger, Throwable $e): array
    {
        return self::on($logger) ? ['detail' => $e->getMessage()] : [];
    }

    /**
     * A context as debug off shows it: the `debug` key removed and every Throwable its class alone, at any
     * depth of arrays and stdClass objects, PHP's plain objects (as the JS gate's plain()). Any other object
     * is left as it is.
     *
     * @param array<mixed> $context
     * @return array<mixed>
     */
    public static function plain(array $context): array
    {
        return self::classesOnly($context);
    }

    /**
     * @param array<mixed> $values
     * @return array<mixed>
     */
    private static function classesOnly(array $values): array
    {
        // The detail key at any depth, as the JS gate's plain() leaves it out of every plain object.
        unset($values[self::DETAIL]);
        foreach ($values as $key => $value) {
            if ($value instanceof Throwable) {
                $values[$key] = $value::class;
            } elseif (is_array($value)) {
                $values[$key] = self::classesOnly($value);
            } elseif ($value instanceof stdClass) {
                // A decoded JSON object, PHP's plain object: a copy, the caller's left as it is.
                $values[$key] = (object) self::classesOnly(get_object_vars($value));
            }
        }
        return $values;
    }
}
