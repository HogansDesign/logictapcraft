<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Backend;

use Closure;
use LogicTapcraft\Access\AccessControlInterface;
use LogicTapcraft\Access\Gate;
use LogicTapcraft\Controllers\DataSourceController;
use LogicTapcraft\Controllers\EditorController;
use LogicTapcraft\Controllers\EvaluationController;
use LogicTapcraft\Controllers\HitsController;
use LogicTapcraft\Controllers\PracticeController;
use LogicTapcraft\Controllers\RuleApiController;
use LogicTapcraft\Controllers\TapRulesController;
use LogicTapcraft\DataSources\DataSourceInterface;
use LogicTapcraft\Exceptions\DataSourceException;
use LogicTapcraft\Repositories\RuleSourceInterface;
use LogicTapcraft\Repositories\TapRulesCache;
use LogicTapcraft\Services\DataSourceService;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;
use Throwable;

/**
 * Every address the Rule Editor, the Practice Lane and the browser's engine ask of your server, each handed to the
 * package's controller for it and answered as [status, body]. The request is given, never read from PHP, so your framework
 * can call it from a route of its own; FrontDoor calls it for a host with none.
 *
 * Every address but /ping asks your access control for its section first, before anything is opened (403 otherwise, and with no
 * user at all). The editor's, the rules' and the lane's controllers ask it again for themselves, since you may mount one alone: make
 * its answer cheap, and the same twice in a request:
 *
 * | Address                                                      | Section  | There when             |
 * |--------------------------------------------------------------|----------|------------------------|
 * | POST /evaluate, /tap-rules, /hits, /data-source/{name}       | demo     | always                 |
 * | /practice/{action}                                           | practice | the config's practice  |
 * | /editor/{action}, /rules, /rule, /rule/{id}, /operators, /health | rules | the config's editor   |
 *
 * A POST is JSON: one not labelled Content-Type: application/json is answered 415. Another site can make a browser send a
 * text/plain POST without asking first, and /evaluate runs your handlers; one labelled application/json it cannot send without a
 * CORS preflight.
 *
 * A part the config switches off is not there: its address answers 404, {"error": "Not Found"}, as any other this does not
 * know, to everyone. With sources off, no Tapcraft Source is registered, so asking for one is asking for a source there is not.
 *
 * Starter code: use it as it is, or copy it and make it yours.
 */
final class Routes
{
    /** The answer to an address that is not there, or belongs to a part that is off. */
    public const array NOT_FOUND = [404, ['error' => 'Not Found']];

    /** The answer to a POST not labelled application/json, where the controller is not given the label. */
    private const array NOT_JSON = [415, ['success' => false, 'data' => null, 'error' => 'Send the request as JSON: Content-Type: application/json.', 'error_code' => 'NOT_JSON']];

    private readonly LoggerInterface $logger;

    /**
     * @param Stores $stores what your config names, opened: a files store's folder is made here when it is missing
     * @param LoggerInterface $logger yours, or LogService
     * @param AccessControlInterface $access who is acting on this request, and what they may use
     * @param (Closure(): iterable<DataSourceInterface>)|null $sources your own data sources, asked for only by a request that reads one,
     *        the config's dataSources.folder made for them when it is missing
     * @param (Closure(): iterable<DataSourceInterface>)|null $tapcraftSources the Tapcraft Sources you
     *        run, asked for only when the config's sources names some. When it throws, that is logged and the rest goes on without
     *        them; so is one whose name is taken, that one alone. The name of one that is not answered stays taken: asking for it fails, and no caller can send data as it
     * @param array<string, callable(array<string, mixed>, array<string, mixed>): void> $reactionHandlers your handlers for `call` reactions, by name
     * @param CacheInterface|null $cache your own PSR-16 cache, for a config that names none (Stores::cache())
     */
    public function __construct(
        private readonly Stores $stores,
        LoggerInterface $logger,
        private readonly AccessControlInterface $access,
        private readonly ?Closure $sources = null,
        private readonly ?Closure $tapcraftSources = null,
        private readonly array $reactionHandlers = [],
        private readonly ?CacheInterface $cache = null,
    ) {
        $this->logger = $stores->services->logger($logger);
        $stores->makeFolders();
    }

    /**
     * @param string $path the address, below wherever you mount these: /editor/rules
     * @param string $body the request's body as sent, never decoded: an empty {} must stay an object
     * @param string|null $contentType the request's Content-Type, as sent
     * @param array<string, mixed> $query the request's query (GET /rules reads its type and area)
     * @return array{int, array<mixed>} the status, and the body to send as JSON
     */
    public function answer(string $method, string $path, string $body = '', ?string $contentType = null, array $query = []): array
    {
        $services = $this->stores->services;
        $config = $services->config();
        if ($method === 'GET' && $path === '/ping') {
            return [200, ['pong' => true]];
        }
        if (preg_match('#^/editor/([a-z_]+)$#D', $path, $m) === 1) {
            return !$config->editor ? self::NOT_FOUND
                : $this->refused(AccessControlInterface::RULES, false) ?? (new EditorController($services->rules(), $this->access, $this->logger, reserved: $services->reserved(), ruleCache: $this->ruleCache(),
                    hitsReport: $services->ruleHitsReport()))->handle($method, $m[1], $body, $contentType);
        }
        if (preg_match('#^/(rules|rule(?:/[^/]+)?|operators|health)$#D', $path, $m) === 1) {
            return !$config->editor ? self::NOT_FOUND
                : $this->refused(AccessControlInterface::RULES) ?? (new RuleApiController($services->rules(), $this->access, $this->logger, reserved: $services->reserved()))->handle($method, $m[1], $body, $contentType, $query);
        }
        if (preg_match('#^/practice/([a-z_]+)$#D', $path, $m) === 1) {
            return $config->practice === null ? self::NOT_FOUND : $this->practice($method, $m[1], $body, $contentType);
        }
        if ($method !== 'POST') {
            return self::NOT_FOUND;
        }
        $answer = match (true) {
            $path === '/evaluate' => fn(): array => (new EvaluationController($this->tapRules(), $this->dataSources(), $this->logger,
                reactionHandlers: $this->reactionHandlers, hits: $services->phpHits()))->handle($body),
            $path === '/tap-rules' => fn(): array => (new TapRulesController($this->tapRules(), $this->logger))->handle($body),
            $path === '/hits' => fn(): array => (new HitsController($services->ruleHits(), $this->logger))->handle($body, $contentType),
            preg_match('#^/data-source/([A-Za-z0-9_-]+)$#D', $path, $m) === 1 => fn(): array => (new DataSourceController($this->dataSources(), $this->logger))->handle($m[1], $body),
            default => null,
        };
        if ($answer === null) {
            return self::NOT_FOUND;
        }
        // These four controllers ask no access control of their own, so it is asked here; and three are not given the label.
        return $this->refused(AccessControlInterface::DEMO) ?? ($path === '/hits' || self::isJson($contentType) ? $answer() : self::NOT_JSON);
    }

    /**
     * The refusal of whoever is acting, or null when they may use $section: asked before a store, a cache or a data source is
     * opened for them.
     *
     * @param bool $envelope whether the address answers in the API's envelope, or as the two screens' controllers do
     * @return array{int, array<string, mixed>}|null
     */
    private function refused(string $section, bool $envelope = true): ?array
    {
        [, $refused] = Gate::check($this->access, $section);
        return $refused === null || !$envelope ? $refused : [$refused[0], ['success' => false, 'data' => null, ...$refused[1]]];
    }

    /** Whether a Content-Type header names application/json (any case; parameters such as charset may follow). */
    private static function isJson(?string $contentType): bool
    {
        return $contentType !== null && strtolower(trim(explode(';', $contentType, 2)[0])) === 'application/json';
    }

    /** The Practice Lane, over its own store and never the rules. Only its Tapcraft Source and sandbox actions are given the data sources. */
    private function practice(string $method, string $action, string $body, ?string $contentType): array
    {
        $refused = $this->refused(AccessControlInterface::PRACTICE, false);
        if ($refused !== null) {
            return $refused;
        }
        $services = $this->stores->services;
        return (new PracticeController($services->practice(), $services->practiceData(), $this->access, $this->logger, $services->practiceHits(),
            in_array($action, ['sources', 'source', 'sandbox'], true) ? $this->dataSources() : null,
            $this->stores->cache('sandbox', $this->cache)))->handle($method, $action, $body, $contentType);
    }

    /** The rule cache, when the config switches it on; null when it is off, and then no cache is opened for it. */
    private function ruleCache(): ?TapRulesCache
    {
        $services = $this->stores->services;
        return ($services->config()->ruleCache['enabled'] ?? false) ? $services->ruleCache($this->stores->cache('rules', $this->cache), $this->logger) : null;
    }

    private function tapRules(): RuleSourceInterface
    {
        return $this->ruleCache() ?? $this->stores->services->rules();
    }

    private function dataSources(): DataSourceService
    {
        $services = $this->stores->services;
        $service = $services->dataSources($this->logger, $this->stores->cache('answers', $this->cache));
        if ($this->sources !== null) {
            $this->stores->makeDataSourceFolder();
            foreach (($this->sources)() as $source) {
                $service->register($source);
            }
        }
        if (!$services->config()->sources) {   // false, or an empty list
            return $service;
        }
        if ($this->tapcraftSources === null) {
            $this->logger->warning('The config\'s sources is on, but nothing here builds them: give the front door its tapcraftSources.');
            $this->keepNames($service, $services->config()->sources);
            return $service;
        }
        try {
            foreach (($this->tapcraftSources)() as $source) {
                try {
                    $service->register($source);
                } catch (Throwable $e) {   // its name taken by one of yours, or no name
                    $this->logger->error('A Tapcraft Source could not be registered; the rest goes on without it.', ['source' => $source->getName(), 'exception' => $e]);
                }
            }
        } catch (Throwable $e) {
            $this->logger->error('Tapcraft Sources could not be set up; the rest goes on without them.', ['exception' => $e]);
        }
        $this->keepNames($service, $services->config()->sources);
        return $service;
    }

    /**
     * Registers, under each name the config's sources gives that nothing holds, a source that always fails: a rule that reads one drops
     * out, and /evaluate refuses a caller who sends data under its name, as it does while the source is there.
     *
     * @param array<string, array<array-key, mixed>> $sources the config's sources
     */
    private function keepNames(DataSourceService $service, array $sources): void
    {
        // exploited, given a list, is two sources: review reads the list.
        $names = [...array_keys($sources), ...(array_key_exists('list', $sources['exploited'] ?? []) ? ['review'] : [])];
        foreach ($names as $name) {
            if (preg_match(DataSourceService::NAME, (string) $name) !== 1 || $service->has((string) $name)) {
                continue;
            }
            $service->register(new class ((string) $name) implements DataSourceInterface {
                public function __construct(private readonly string $name)
                {
                }

                public function getName(): string
                {
                    return $this->name;
                }

                public function validate(array $criteria): array
                {
                    return [];
                }

                public function fetch(array $criteria = []): array
                {
                    throw DataSourceException::fetchFailed($this->name, new RuntimeException('it could not be set up'));
                }

                public function getCacheKey(array $criteria): string
                {
                    return '';
                }

                public function getCacheTTL(): int
                {
                    return 0;
                }
            });
        }
    }
}
