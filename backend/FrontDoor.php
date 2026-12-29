<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Backend;

use Closure;
use Error;
use LogicTapcraft\Access\AccessControlInterface;
use LogicTapcraft\Config\LogicTapcraftConfig;
use LogicTapcraft\Logging\DebugGate;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use Throwable;

/**
 * Answers the request PHP is serving, from your config: the log and the stores opened, the address handed to Routes, the
 * answer sent as JSON. For a host with no framework; backend/index.php.dist is the small file your web server points at.
 *
 * A failure nothing caught, a fatal PHP error or a config file that cannot be read included, answers 500 in the API's envelope, its detail only in your log. PHP's own
 * error log says why when the config could not be read (a logger of your own is told only that it failed), and when your log itself fails. Whatever PHP or your code printed meanwhile is left out: the
 * body is the answer alone.
 *
 * Starter code: use it as it is, or copy it and make it yours.
 */
final class FrontDoor
{
    public const string FAILED_MESSAGE = 'The request failed. The details are in the server log.';

    /** The log, once a request has opened it. */
    private ?LoggerInterface $log = null;

    /** How many output buffers were open before respond() opened its own. */
    private ?int $buffers = null;

    private bool $sent = false;

    /**
     * @param mixed $config what your logictapcraft.config.php returns; or a function that reads the file, so one that is missing or
     *        holds a mistake is answered as any failure
     * @param AccessControlInterface|Closure(): string $access your own access control; or a function that answers who is signed
     *        in ('' for no one, who is refused), and the config's access then says what they may use
     * @param string $prefix where your web server mounts this: /tapcraft, or '' for the top
     * @param (Closure(\LogicTapcraft\Config\Services): iterable<\LogicTapcraft\DataSources\DataSourceInterface>)|null $sources your own data sources
     * @param (Closure(Stores, CacheInterface|null, LoggerInterface): iterable<\LogicTapcraft\DataSources\DataSourceInterface>)|null $tapcraftSources the Tapcraft Sources
     *        the config names, asked for only when it names some: given the stores, $cache and the log, to name one that can't be set up
     * @param array<string, callable(array<string, mixed>, array<string, mixed>): void> $reactionHandlers your handlers for `call` reactions, by name
     * @param LoggerInterface|null $logger your own logger; none, and the config's log is written
     * @param CacheInterface|null $cache your own PSR-16 cache, for a config that names none
     * @param (Closure(string, string, string, ?string, array<string, mixed>): (array{int, array<mixed>}|null))|null $own addresses of
     *        your own, tried first: given the method, the path below the prefix, the body, the Content-Type and the query, it answers
     *        [status, body], or null for an address that is not yours. Ask your access control in it: nothing is asked for you
     */
    public function __construct(
        private readonly mixed $config,
        private readonly AccessControlInterface|Closure $access,
        private readonly string $prefix = '',
        private readonly ?Closure $sources = null,
        private readonly ?Closure $tapcraftSources = null,
        private readonly array $reactionHandlers = [],
        private readonly ?LoggerInterface $logger = null,
        private readonly ?CacheInterface $cache = null,
        private readonly ?Closure $own = null,
    ) {
    }

    /** Reads the request from PHP, and sends its answer. */
    public function respond(): void
    {
        ini_set('display_errors', '0');   // out of memory, PHP drops every buffer and prints its page of HTML first: its words go to its log, never the answer
        $this->buffers = ob_get_level();
        ob_start();
        register_shutdown_function($this->stopped(...));
        [$status, $json] = $this->answer((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH),
            (string) file_get_contents('php://input'), $_SERVER['CONTENT_TYPE'] ?? null, $_GET);
        $this->send($status, $json);
    }

    /**
     * What PHP runs as the request ends: a fatal error that stopped it (memory or time run out) is logged, and answered.
     *
     * @param array{type: int, message: string, file: string, line: int}|null $error PHP's last error; a test passes one
     */
    public function stopped(?array $error = null): void
    {
        $error ??= error_get_last();
        if ($this->sent || $error === null || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            return;
        }
        // PHP's own text, its file and line are detail: written only with the config's debug on. With no log, PHP has already said it in its own.
        $this->tell('A fatal PHP error stopped the request.', ['type' => $error['type'],
            LogService::DETAIL => ['message' => $error['message'], 'file' => $error['file'], 'line' => $error['line']]]);
        $this->send(500, self::failed());
    }

    /** Sends the answer, once: never a second body after the first, nor one after an answer already on its way. */
    private function send(int $status, string $json): void
    {
        while (ob_get_level() > ($this->buffers ?? ob_get_level()) && ob_end_clean()) {
            // what was printed meanwhile, left out
        }
        if ($this->sent || headers_sent()) {
            return;
        }
        $this->sent = true;
        http_response_code($status);
        header('Content-Type: application/json');
        header('X-Content-Type-Options: nosniff');   // an answer may quote what was asked: JSON, never read as a page
        echo $json;
    }

    /**
     * @param string $path the request's path, the prefix included
     * @param array<string, mixed> $query
     * @return array{int, string} the status, and the body's JSON
     */
    public function answer(string $method, string $path, string $body = '', ?string $contentType = null, array $query = []): array
    {
        // Your own logger is given no detail until the config says debug is on; LogService reads the same switch itself.
        $this->log = $this->logger === null ? null : DebugGate::gate($this->logger);
        $read = false;
        try {
            $config = $this->config instanceof Closure ? ($this->config)() : $this->config;
            $log = $this->log = match (true) {
                $this->logger === null => LogService::fromConfig($config),
                $this->logger instanceof DebugGate => $this->logger,
                default => new DebugGate($this->logger, LogicTapcraftConfig::debugSetting($config)),
            };
            $read = true;
            if ($this->prefix !== '' && !str_starts_with($path, $this->prefix . '/')) {
                [$status, $answer] = Routes::NOT_FOUND;
            } else {
                $routes = $this->routes($config, $log);   // a wrong config is found out by any address, yours too
                $asked = [$method, substr($path, strlen($this->prefix)), $body, $contentType, $query];
                [$status, $answer] = ($this->own !== null ? ($this->own)(...$asked) : null) ?? $routes->answer(...$asked);
            }
            return [$status, json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
        } catch (Throwable $e) {
            if (!$read) {
                // The config's own refusal names a setting, never a secret; a mistake in the file itself, its line. A logger of yours is
                // given the class alone, since no debug could be read: so this is said here whether you have one or not.
                error_log('LogicTapcraft could not read its config as far as its log: ' . $e->getMessage() . ($e instanceof Error ? " in {$e->getFile()} on line {$e->getLine()}" : ''));
            }
            $this->tell('An exception was not caught; the request failed.', ['exception' => $e]);
            return [500, self::failed()];
        }
    }

    /**
     * Tells the log, when one is open. One that throws (a full disk, a service that is down) never costs the request its answer: PHP's
     * own error log names what could not be written.
     *
     * @param array<string, mixed> $context
     */
    private function tell(string $line, array $context): void
    {
        try {
            $this->log?->critical($line, $context);
        } catch (Throwable $e) {
            error_log("LogicTapcraft could not write to its log ($line): " . $e::class);
        }
    }

    private static function failed(): string
    {
        return json_encode(['success' => false, 'data' => null, 'error' => self::FAILED_MESSAGE, 'error_code' => 'FAILED'], JSON_THROW_ON_ERROR);
    }

    private function routes(mixed $config, LoggerInterface $log): Routes
    {
        $stores = new Stores(LogicTapcraftConfig::fromArray($config));
        $services = $stores->services;
        [$sources, $tapcraft, $cache] = [$this->sources, $this->tapcraftSources, $this->cache];
        return new Routes($stores, $log, $this->access instanceof Closure ? $services->access($this->access) : $this->access,
            $sources === null ? null : static fn(): iterable => $sources($services),
            $tapcraft === null ? null : static fn(): iterable => $tapcraft($stores, $cache, $log), $this->reactionHandlers, $cache);
    }
}
