<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Controllers;

use LogicTapcraft\Access\AccessControlInterface;
use LogicTapcraft\Access\Gate;
use LogicTapcraft\Cases\RuleCases;
use LogicTapcraft\DataSources\Common\ShelvedSource;
use LogicTapcraft\DataSources\TapcraftSourceInterface;
use LogicTapcraft\Editor\PracticeCopies;
use LogicTapcraft\Exceptions\DataSourceException;
use LogicTapcraft\Logging\DebugGate;
use LogicTapcraft\Repositories\PracticeDataRepositoryInterface;
use LogicTapcraft\Repositories\StudentRulesInterface;
use LogicTapcraft\Services\DataSourceService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The Practice Lane's Tapcraft Sources: the host's registered data sources that are one (TapcraftSourceInterface),
 * official and public, each with its worked Tap Rules, with no framework. PracticeController routes these actions here:
 *
 *   GET  sources  {"sources": [{"source": "recalls", "provider": "NHTSA", "sets": ["LTC_NHTSA_RECALLS · CHECK_OUT"]}], "sandbox": true}:
 *                 every registered Tapcraft Source, in the order registered (none when the host gave no data sources, or none
 *                 of them is one), and whether the lane keeps sandboxes (PracticeSandboxController) or imports copies
 *   POST source   {"source": "recalls"}: asks the source for its sampleKey() as a tap would, then imports its worked
 *                 rules as copies (each switched on) with its answer and its sample() as the data, as the lane's import
 *                 does (Editor\PracticeCopies, all or nothing). A source that can't answer just now imports nothing: 503, its reason (unread())
 *
 * The access control is asked once, before anything is read. offered() and opened() are how a Tapcraft Source is found
 * and opened, here and in PracticeSandboxController alike.
 */
final class PracticeSourcesController
{
    /** The host's logger behind the gate (DebugGate::gate()). */
    private readonly LoggerInterface $logger;

    /**
     * @param DataSourceService|null $sources the host's registered data sources; null offers none
     * @param bool $sandbox whether the lane keeps sandboxes (the host gave PracticeController a cache): said with the list
     */
    public function __construct(
        private readonly StudentRulesInterface $rules,
        private readonly PracticeDataRepositoryInterface $data,
        private readonly AccessControlInterface $access,
        LoggerInterface $logger,
        private readonly ?DataSourceService $sources = null,
        private readonly bool $sandbox = false,
    ) {
        $this->logger = DebugGate::gate($logger);
    }

    /**
     * @param string $body the raw JSON request body; empty for GET
     * @return array{0: int, 1: array<string, mixed>} [HTTP status, JSON body]
     */
    public function handle(string $method, string $action, string $body = '', ?string $contentType = null): array
    {
        try {
            [$user, $refused] = Gate::check($this->access, AccessControlInterface::PRACTICE);
            if ($refused !== null) {
                return $refused;
            }
            return match ([strtoupper($method), $action]) {
                ['GET', 'sources'] => [200, ['sources' => array_map(self::shown(...), $this->tapcraftSources()), 'sandbox' => $this->sandbox]],
                ['POST', 'source'] => $this->import($user, $body, $contentType),
                default => [405, ['error' => "practice/$action is answered to " . ($action === 'sources' ? 'GET' : 'POST') . ' only.', 'reason' => 'method_not_allowed']],
            };
        } catch (Throwable $e) {
            $this->logger->error('LogicTapcraft practice Tapcraft Source request failed', ['method' => $method, 'action' => $action, 'exception' => $e]);
            return [500, ['error' => 'The practice request failed. The details are in the server log.'] + DebugGate::detail($this->logger, $e)];
        }
    }

    /** @return list<TapcraftSourceInterface> */
    private function tapcraftSources(): array
    {
        return $this->sources?->tapcraftSources() ?? [];
    }

    /** @return array{source: string, provider: string, sets: list<string>} */
    private static function shown(TapcraftSourceInterface $source): array
    {
        return ['source' => $source->getName(), 'provider' => $source->provider(), 'sets' => RuleCases::fromFolder($source->workedRules())->sets()];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function import(string $user, string $body, ?string $contentType): array
    {
        if (!self::isJson($contentType)) {
            return [415, ['error' => 'Send the request as JSON: Content-Type: application/json.']];
        }
        $asked = json_decode(trim($body), true);
        $name = is_array($asked) && is_string($asked['source'] ?? null) ? $asked['source'] : null;
        if ($name === null) {
            return [400, ['error' => 'Send {"source": "<name>"}: the Tapcraft Source whose worked rules to import.']];
        }
        $offered = self::offered($this->sources, $name);
        if ($offered === null) {
            return [404, ['error' => 'No Tapcraft Source here goes by that name, or it could not be set up: the server log names one that could not.', 'reason' => 'unknown_source']];
        }
        try {
            ['rules' => $rules, 'data' => $data] = self::opened($this->sources, $offered);
        } catch (DataSourceException $e) {
            return self::unread($this->logger, $offered, $e, 'nothing was imported', 'import again');
        }
        [$status, $done] = (new PracticeCopies($this->rules, $this->data, $this->logger))->import($user, $rules, $data);
        return [$status, $status === 200 ? $done + ['source' => self::shown($offered)] : $done];
    }

    /** The registered Tapcraft Source named $name, or null when none goes by it. */
    public static function offered(?DataSourceService $sources, string $name): ?TapcraftSourceInterface
    {
        return array_find($sources?->tapcraftSources() ?? [], static fn(TapcraftSourceInterface $s): bool => $s->getName() === $name);
    }

    /**
     * The answer when a Tapcraft Source can't be opened just now, logged with its cause: 503. `refreshable` is whether a
     * refresh can help: a source that answers from the Shelf (ShelvedSource) and has no copy there it can read. Any other
     * asks for itself, so its own words say what went wrong (DataSourceException's, safe to show), and no refresh is named.
     *
     * @param string $so what did not happen: "nothing was imported"
     * @param string $then what to do once it is refreshed: "import again"
     * @return array{0: int, 1: array<string, mixed>}
     */
    public static function unread(LoggerInterface $logger, TapcraftSourceInterface $offered, DataSourceException $e, string $so, string $then): array
    {
        $logger->error('A Tapcraft Source could not be read for the Practice Lane.', ['source' => $offered->getName(), 'reason' => $e->reason, 'exception' => $e]);
        $refreshable = $offered instanceof ShelvedSource && $e->reason === 'fetch_failed';
        return [503, [
            'error' => $refreshable
                ? "{$offered->provider()} could not be read: no copy of it is kept, or the one kept could not be read, so $so. Refresh it, then $then."
                : $e->getMessage() . ' ' . ucfirst($so) . '.',
            'reason' => $e->reason, 'source' => $offered->getName(), 'provider' => $offered->provider(), 'refreshable' => $refreshable]];
    }

    /**
     * A Tapcraft Source opened as the lane opens it: every set of its worked rules (each switched on), and as the data its
     * answer for sampleKey(), asked as a tap asks it (through the service, its checks and cache and all), with its sample().
     * Both decoded with their objects kept, so an empty {} stays {}.
     *
     * @return array{rules: list<\stdClass>, data: \stdClass}
     * @throws DataSourceException when the source can't answer just now
     * @throws \RuntimeException when its worked rules are not a rules folder: the host's own files, a failure
     */
    public static function opened(?DataSourceService $sources, TapcraftSourceInterface $offered): array
    {
        $cases = RuleCases::fromFolder($offered->workedRules());
        if ($cases->problems() !== []) {
            throw new \RuntimeException("The worked rules of {$offered->getName()} are not a rules folder: " . implode('; ', $cases->problems()));
        }
        $answer = $sources?->load($offered->getName(), ['foreign_key' => $offered->sampleKey()]) ?? [];
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
        $rules = json_decode((string) json_encode(array_merge(...array_map($cases->rules(...), $cases->sets())), $flags));
        $data = json_decode((string) json_encode([$offered->getName() => $answer] + $offered->sample($answer), $flags));
        return ['rules' => $rules, 'data' => $data];
    }

    /** Whether a Content-Type header names application/json (any case; parameters such as charset may follow). */
    private static function isJson(?string $contentType): bool
    {
        return $contentType !== null && strtolower(trim(explode(';', $contentType, 2)[0])) === 'application/json';
    }
}
