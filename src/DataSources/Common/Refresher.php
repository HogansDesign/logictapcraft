<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\DataSources\Common;

use LogicTapcraft\Logging\DebugGate;
use LogicTapcraft\Services\JsonData;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Keeps a source's copies fresh: for each of its keys, the Breaker is asked, the Feed downloads, the answer is
 * held to JSON, and only then does it replace the copy on the Shelf. A failure leaves the last good copy where
 * it is. Run it from a timer, a job or a button, never from a tap.
 */
final class Refresher
{
    public const string REFRESHED = 'refreshed';
    public const string FAILED = 'failed';
    /** The breaker is open: the provider was not asked. */
    public const string RESTING = 'resting';

    /** The host's logger behind the gate (DebugGate::gate()). */
    private readonly LoggerInterface $logger;

    public function __construct(private readonly Shelf $shelf, private readonly Breaker $breaker, LoggerInterface $logger)
    {
        $this->logger = DebugGate::gate($logger);
    }

    /** @return array<string, self::*> each key's outcome; one key's failure never stops the next */
    public function refresh(ShelvedSource $source, Feed $feed): array
    {
        $outcomes = [];
        foreach ($source->keys() as $key) {
            $outcomes[$key] = $this->one($source->getName(), $key, $feed, $source->tuning());
        }
        return $outcomes;
    }

    /** @return self::* */
    private function one(string $name, string $key, Feed $feed, Tuning $tuning): string
    {
        try {
            if ($this->breaker->isOpen($name, $key)) {
                return self::RESTING;
            }
            $data = $feed->download($key, $tuning->timeout);
            $problem = JsonData::problem($data, $name);
            if ($problem === null && $this->shelf->put($name, $key, $data, $tuning)) {
                $this->breaker->succeeded($name, $key);
                return self::REFRESHED;
            }
            $why = ['reason' => $problem === null ? 'the cache did not keep it' : "it is not JSON: $problem"];
        } catch (Throwable $e) {
            $why = ['exception' => $e];
        }
        $this->logger->error('A data source could not be refreshed; its last copy stands.', ['source' => $name, 'key' => $key] + $why);
        $this->count($name, $key, $tuning);
        return self::FAILED;
    }

    private function count(string $name, string $key, Tuning $tuning): void
    {
        try {
            $this->breaker->failed($name, $key, $tuning);
        } catch (Throwable $e) {
            $this->logger->warning('A failed refresh could not be counted: the cache is down.', ['source' => $name, 'key' => $key, 'exception' => $e]);
        }
    }
}
