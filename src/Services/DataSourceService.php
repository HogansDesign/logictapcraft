<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Services;

use LogicTapcraft\DataSources\DataSourceInterface;
use LogicTapcraft\DataSources\MemoryCache;
use LogicTapcraft\DataSources\TapcraftSourceInterface;
use LogicTapcraft\Exceptions\DataSourceException;
use LogicTapcraft\Logging\DebugGate;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use Throwable;

/**
 * The registry of a host's data sources, and the one way their data is consumed. load() validates the
 * request, answers from the cache when it can, fetches otherwise, and refuses an answer that is not
 * JSON (JsonData), cached or fresh: what a source hands over is checked here, once, before any rule
 * reads it.
 *
 * The same service answers the JS engine's DataLoader (through the host's backend) and the PHP engine's
 * server-side evaluations, so both read the same data the same way.
 *
 * The cache is any PSR-16 cache the host runs (MemoryCache, for one request, when it passes none). An
 * answer is kept under logictapcraft_source_<sha1 of [the source's name, its cache key] as JSON>, a key every
 * PSR-16 cache accepts, for the source's TTL in seconds. The cache only saves a fetch: a read that
 * throws is a miss and a write that throws or answers false keeps nothing, each a warning, so a cache that is down never
 * takes out a source that can still answer.
 */
final class DataSourceService
{
    /** @var array<string, DataSourceInterface> */
    private array $sources = [];

    /** The host's logger behind the gate (DebugGate::gate()). */
    private readonly LoggerInterface $logger;

    public function __construct(
        LoggerInterface $logger,
        private readonly CacheInterface $cache = new MemoryCache(),
    ) {
        $this->logger = DebugGate::gate($logger);
    }

    /**
     * What a data source may be named: a letter first, a letter or a digit last, and only letters,
     * digits, _ and - between. Every such name is a key of the data alike in PHP and JavaScript, so a
     * rule reads the source the same in either port (the JS engine's SOURCE_NAME).
     */
    public const string NAME = '/^[A-Za-z](?:[A-Za-z0-9_-]*[A-Za-z0-9])?$/D';

    /**
     * @throws InvalidArgumentException when the name is not one (NAME)
     * @throws DataSourceException when the name is already taken
     */
    public function register(DataSourceInterface $source): self
    {
        $name = $source->getName();
        if (preg_match(self::NAME, $name) !== 1) {
            throw new InvalidArgumentException('Invalid data source name: '
                . json_encode($name, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
                . ': it starts with a letter, ends with a letter or a digit, and holds only letters, digits, _ and - between.');
        }
        if (isset($this->sources[$name])) {
            throw DataSourceException::alreadyRegistered($name);
        }
        $this->sources[$name] = $source;
        return $this;
    }

    public function has(string $name): bool
    {
        return isset($this->sources[$name]);
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->sources);
    }

    /** @return list<TapcraftSourceInterface> every registered Tapcraft Source (TapcraftSourceInterface), in the order registered */
    public function tapcraftSources(): array
    {
        return array_values(array_filter($this->sources, static fn(DataSourceInterface $s): bool => $s instanceof TapcraftSourceInterface));
    }

    /**
     * One source's data for one request.
     *
     * @param array<string, mixed> $criteria
     * @return array<mixed>
     * @throws DataSourceException not found, invalid criteria, fetch failed, or invalid data format
     */
    public function load(string $name, array $criteria = []): array
    {
        $source = $this->sources[$name] ?? throw DataSourceException::notFound($name);

        // validate() runs on every request, before the cache: it is where a source establishes trust, so
        // an answer cached for one caller is never served to another the source would refuse.
        $errors = $this->asked($name, 'validate',
            static fn(): array => $source->validate($criteria));
        if ($errors !== []) {
            throw DataSourceException::invalidCriteria($name, array_values($errors));
        }

        $ttl = $this->asked($name, 'getCacheTTL',
            static fn(): int => $source->getCacheTTL());
        $key = self::cacheKey($name, $this->asked($name, 'getCacheKey',
            static fn(): string => $source->getCacheKey($criteria)));
        $cacheDown = false;
        if ($ttl > 0) {
            $cached = $this->cached($name, $key, $cacheDown);
            if (is_array($cached)) {
                // The cache is the host's store: what it hands back is held to the same form.
                return self::json($name, $cached);
            }
        }

        $data = $this->asked($name, 'fetch',
            static fn(): array => $source->fetch($criteria));

        $data = self::json($name, $data);

        // Kept even after a failed read (a corrupt entry is replaced so); a cache that fails both ways is
        // down, and its one warning, the read's, says so.
        if ($ttl > 0) {
            $this->keep($name, $key, $data, $ttl, $cacheDown);
        }
        return $data;
    }

    /**
     * Asks the source one of its methods. Each may throw only DataSourceException (DataSourceInterface):
     * anything else breaks the contract, is logged naming the method (fixed text, the exception in its
     * context) and is refused as a failed fetch all the same, so load() throws nothing but
     * DataSourceException and a caller that catches it loses only this source.
     *
     * @template T
     * @param 'validate'|'getCacheTTL'|'getCacheKey'|'fetch' $method
     * @param callable(): T $ask
     * @return T
     * @throws DataSourceException
     */
    private function asked(string $name, string $method, callable $ask): mixed
    {
        try {
            return $ask();
        } catch (DataSourceException $e) {
            throw $e;
        } catch (Throwable $e) {
            $context = ['source' => $name, 'exception' => $e];
            match ($method) {
                'validate' => $this->logger->error('Data source broke its contract: validate() threw something other than a DataSourceException.', $context),
                'getCacheTTL' => $this->logger->error('Data source broke its contract: getCacheTTL() threw something other than a DataSourceException.', $context),
                'getCacheKey' => $this->logger->error('Data source broke its contract: getCacheKey() threw something other than a DataSourceException.', $context),
                'fetch' => $this->logger->error('Data source broke its contract: fetch() threw something other than a DataSourceException.', $context),
            };
            throw DataSourceException::fetchFailed($name, $e);
        }
    }

    /**
     * The cached answer, or null when there is none or the cache can't be read: a miss, with one warning,
     * and $down set, so a cache that then refuses the answer too is not warned of twice.
     */
    private function cached(string $name, string $key, bool &$down): mixed
    {
        try {
            return $this->cache->get($key);
        } catch (Throwable $e) {
            $down = true;
            $this->logger->warning('Data source cache could not be read; the source is asked instead.',
                ['source' => $name, 'exception' => $e, DebugGate::DETAIL => ['key' => $key]]);
            return null;
        }
    }

    /**
     * Keeps an answer for its TTL. A cache that refuses it (throws, or answers false) keeps nothing: a
     * warning, but none when the read already warned ($down: the same outage), and the answer is
     * returned all the same.
     *
     * @param array<mixed> $data
     */
    private function keep(string $name, string $key, array $data, int $ttl, bool $down = false): void
    {
        try {
            if ($this->cache->set($key, $data, $ttl)) {
                return;
            }
            $context = ['source' => $name, 'reason' => 'set() answered false', DebugGate::DETAIL => ['key' => $key]];
        } catch (Throwable $e) {
            $context = ['source' => $name, 'exception' => $e, DebugGate::DETAIL => ['key' => $key]];
        }
        if ($down) {
            return;
        }
        $this->logger->warning('Data source cache could not keep the answer; the next request asks the source again.', $context);
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     * @throws DataSourceException invalid_data_format, naming the first value JSON cannot carry
     */
    private static function json(string $name, array $data): array
    {
        $problem = JsonData::problem($data, $name);
        if ($problem !== null) {
            throw DataSourceException::invalidDataFormat($name, "a data source is JSON, and $problem", [$problem]);
        }
        return $data;
    }

    /** The cache key for a source's answer: logictapcraft_source_ and 40 hex digits, a key every PSR-16 cache accepts. */
    public static function cacheKey(string $name, string $sourceKey): string
    {
        // The pair as JSON, so no two pairs read as one ("a", "b,c" is never "a,b", "c").
        return 'logictapcraft_source_' . sha1(json_encode([$name, $sourceKey], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }
}
