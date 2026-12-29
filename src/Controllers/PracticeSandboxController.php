<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Controllers;

use LogicTapcraft\Access\AccessControlInterface;
use LogicTapcraft\Access\Gate;
use LogicTapcraft\Editor\PracticeCopies;
use LogicTapcraft\Editor\RuleValidator;
use LogicTapcraft\Exceptions\DataSourceException;
use LogicTapcraft\Logging\DebugGate;
use LogicTapcraft\Logging\RunLog;
use LogicTapcraft\Repositories\PracticeData;
use LogicTapcraft\Repositories\PracticeDataRepositoryInterface;
use LogicTapcraft\Repositories\RuleSourceInterface;
use LogicTapcraft\Repositories\StudentRulesInterface;
use LogicTapcraft\Services\DataSourceService;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use stdClass;
use Throwable;

/**
 * The Practice Lane's sandbox: worked rules to play with, fenced off from the student's own and from the
 * official sets, with no framework. PracticeController routes these actions here, each a POST of JSON naming the
 * sandbox: its key (the random value one browser tab keeps, so its sandbox is its own: it scopes, never guards) and its
 * choice (a Tapcraft Source's name, or "demo").
 *
 *   sandbox            opens it, fresh: a Tapcraft Source's worked rules on a fresh read of the source and its sample(); or,
 *                      for "demo", the rules and data the lane sends (the demo's own)
 *   sandbox_data       its data: read, or with "data" saved
 *   sandbox_evaluate   its rules of {type, area}, read only, run in the PHP engine on {data_sources}, as Run it asks
 *   sandbox_transfer   Transfer a copy: its rules into the student's own (the practice store), an upsert, all or nothing: each
 *                      rule replaces the copy already at its place in its set (Editor\PracticeCopies::transfer()). For "demo",
 *                      with "data": true, its data too, every value the student already has kept
 *
 * It is kept in the host's cache (KEEP_FOR seconds), under the student, the key and the choice: nothing of it is written to
 * the practice store until the student transfers a copy. With no cache given there is no sandbox: 404, `no_sandbox`.
 */
final class PracticeSandboxController
{
    /** How long a sandbox is kept: a tab that closes can no longer reach its own, and the cache lets it go. */
    public const int KEEP_FOR = 86400;

    /** What every sandbox's cache key starts with: a host clears them all by it. */
    public const string PREFIX = 'practice_sandbox_';

    /** The choice that is the demo's worked rules, sent by the lane, not read from a source. */
    public const string DEMO = 'demo';

    /** A sandbox key: the random value one tab keeps. */
    private const string KEY = '/^[A-Za-z0-9_-]{16,64}$/D';

    /** The host's logger behind the gate (DebugGate::gate()). */
    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly StudentRulesInterface $rules,
        private readonly PracticeDataRepositoryInterface $data,
        private readonly AccessControlInterface $access,
        LoggerInterface $logger,
        private readonly ?DataSourceService $sources = null,
        private readonly ?CacheInterface $cache = null,
    ) {
        $this->logger = DebugGate::gate($logger);
    }

    /** The cache key of one student's sandbox: the student, the tab's key and the choice, hashed to a key every cache takes. */
    public static function cacheKey(string $student, string $key, string $choice): string
    {
        return self::PREFIX . substr(hash('sha256', "$student\n$key\n$choice"), 0, 40);
    }

    /**
     * @return array{0: int, 1: array<string, mixed>} [HTTP status, JSON body]
     */
    public function handle(string $method, string $action, string $body = '', ?string $contentType = null): array
    {
        try {
            [$user, $refused] = Gate::check($this->access, AccessControlInterface::PRACTICE);
            if ($refused !== null) {
                return $refused;
            }
            if ($this->cache === null) {
                return [404, ['error' => 'No sandbox here: the host gives the Practice Lane no cache to keep one in.', 'reason' => 'no_sandbox']];
            }
            if (strtoupper($method) !== 'POST') {
                return [405, ['error' => "practice/$action is answered to POST only.", 'reason' => 'method_not_allowed']];
            }
            if ($contentType === null || strtolower(trim(explode(';', $contentType, 2)[0])) !== 'application/json') {
                return [415, ['error' => 'Send the request as JSON: Content-Type: application/json.']];
            }
            $input = json_decode(trim($body));
            $key = $input instanceof stdClass ? ($input->key ?? null) : null;
            $choice = $input instanceof stdClass ? ($input->choice ?? null) : null;
            if (!is_string($key) || preg_match(self::KEY, $key) !== 1 || !is_string($choice) || $choice === '') {
                return [400, ['error' => 'Send {"key": "<this tab\'s sandbox key>", "choice": "<a Tapcraft Source, or demo>"}.']];
            }
            $at = self::cacheKey($user, $key, $choice);
            return match ($action) {
                'sandbox' => $this->open($at, $choice, $input),
                'sandbox_data' => $this->dataOf($at, $input),
                'sandbox_evaluate' => $this->evaluate($at, $input),
                'sandbox_transfer' => $this->transfer($at, $user, $choice, $input),
                default => [404, ['error' => "Unknown practice action: $action"]],
            };
        } catch (Throwable $e) {
            $this->logger->error('LogicTapcraft practice sandbox request failed', ['method' => $method, 'action' => $action, 'exception' => $e]);
            return [500, ['error' => 'The practice request failed. The details are in the server log.'] + DebugGate::detail($this->logger, $e)];
        }
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function open(string $at, string $choice, stdClass $input): array
    {
        if ($choice === self::DEMO) {
            $rules = $input->rules ?? null;
            if (!is_array($rules) || $rules === [] || array_filter($rules, static fn(mixed $r): bool => !$r instanceof stdClass) !== []) {
                return [400, ['error' => 'Send the demo\'s rules: one or more, each a JSON object.']];
            }
            $validator = new RuleValidator($this->rules);
            foreach ($rules as $index => $rule) {
                $problems = $validator->validate(self::arrays($rule));
                if ($problems !== []) {
                    return [422, ['error' => 'A rule of the demo has problems to fix.', 'errors' => $problems, 'index' => $index]];
                }
            }
            $problem = PracticeData::problem($input->data ?? null);
            if ($problem !== null) {
                return [422, ['error' => $problem]];
            }
            return $this->kept($at, ['choice' => $choice, 'label' => is_string($input->label ?? null) ? $input->label : 'The demo', 'rules' => $rules, 'data' => $input->data]);
        }

        $offered = PracticeSourcesController::offered($this->sources, $choice);
        if ($offered === null) {
            return [404, ['error' => 'No Tapcraft Source here goes by that name, or it could not be set up: the server log names one that could not.', 'reason' => 'unknown_source']];
        }
        try {
            ['rules' => $rules, 'data' => $data] = PracticeSourcesController::opened($this->sources, $offered);
        } catch (DataSourceException $e) {
            return PracticeSourcesController::unread($this->logger, $offered, $e, 'no sandbox was opened', 'pick it again');
        }
        // Data the sandbox could not save again is refused now, never after the student has worked in it.
        $problem = PracticeData::problem($data);
        if ($problem !== null) {
            return [422, ['error' => $problem]];
        }
        return $this->kept($at, ['choice' => $choice, 'label' => $offered->provider(), 'rules' => $rules, 'data' => $data]);
    }

    /**
     * Keeps a sandbox, its data as JSON text so an empty {} stays one, and answers it.
     *
     * @param array{choice: string, label: string, rules: list<stdClass>, data: mixed} $sandbox
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function kept(string $at, array $sandbox): array
    {
        // Each rule numbered as it is kept, so both engines name it alike (Run it compares them); a transfer drops the number.
        foreach (array_values($sandbox['rules']) as $i => $rule) {
            $rule->id = $i + 1;
        }
        $text = (string) json_encode($sandbox, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if (!$this->cache?->set($at, $text, self::KEEP_FOR)) {
            throw new \RuntimeException('The sandbox could not be kept in the cache.');
        }
        return [200, self::shown(json_decode($text))];
    }

    /** The sandbox kept under $at, its objects kept; null when it is gone (never opened, its tab closed, or its time up). */
    private function sandbox(string $at): ?stdClass
    {
        $text = $this->cache?->get($at);
        $sandbox = is_string($text) ? json_decode($text) : null;
        return $sandbox instanceof stdClass ? $sandbox : null;
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private static function gone(): array
    {
        return [404, ['error' => 'This sandbox is gone: pick its worked rules again for a fresh one.', 'reason' => 'no_sandbox_open']];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function dataOf(string $at, stdClass $input): array
    {
        $sandbox = $this->sandbox($at);
        if ($sandbox === null) {
            return self::gone();
        }
        if (property_exists($input, 'data')) {
            $problem = PracticeData::problem($input->data);
            if ($problem !== null) {
                return [422, ['error' => $problem]];
            }
            $sandbox->data = $input->data;
            return $this->kept($at, (array) $sandbox);
        }
        return [200, self::shown($sandbox)];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function evaluate(string $at, stdClass $input): array
    {
        $sandbox = $this->sandbox($at);
        if ($sandbox === null) {
            return self::gone();
        }
        [$levels, $problem] = RunLog::levelsFrom(isset($input->log_levels) ? self::arrays($input->log_levels) : null);
        if ($problem !== null) {
            return [422, ['success' => false, 'data' => null, 'error' => $problem, 'error_code' => 'VALIDATION_ERROR']];
        }
        $rules = array_values(array_map(static fn(stdClass $r): array => self::arrays($r), $sandbox->rules));
        $read = new class ($rules) implements RuleSourceInterface {
            /** @param list<array<string, mixed>> $rules */
            public function __construct(private readonly array $rules)
            {
            }

            public function tapRules(string $type, string $area): array
            {
                return array_values(array_filter($this->rules, static fn(array $r): bool => $r['type'] === $type && $r['area'] === $area && (int) $r['active'] === 1));
            }
        };
        $run = new RunLog($levels);
        $logger = DebugGate::gate($this->logger)->withRun($run);
        $asked = json_encode(['type' => $input->type ?? null, 'area' => $input->area ?? null, 'data_sources' => $input->data_sources ?? new stdClass()],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        [$status, $answer] = (new EvaluationController($read, new DataSourceService($logger), $logger))->handle($asked);
        return [$status, $answer + ['log' => $run->lines(), 'debug' => DebugGate::on($logger)]];
    }

    /**
     * Transfer a copy: the sandbox's rules into the student's own, all or nothing (Editor\PracticeCopies::transfer()); with
     * `data` true, the demo's data as well, every value the student already has kept. A Tapcraft Source's never is: a kept
     * copy would go stale in place of the answer read fresh each time the source is picked.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function transfer(string $at, string $user, string $choice, stdClass $input): array
    {
        $keep = property_exists($input, 'data') ? $input->data : false;
        if (!is_bool($keep)) {
            return [400, ['error' => 'data is true, to keep the demo\'s data as well, or false.']];
        }
        if ($keep && $choice !== self::DEMO) {
            return [422, ['error' => 'Only the demo\'s data can be kept: a Tapcraft Source is read fresh each time it is picked.']];
        }
        $sandbox = $this->sandbox($at);
        if ($sandbox === null) {
            return self::gone();
        }
        [$status, $done] = (new PracticeCopies($this->rules, $this->data, $this->logger))->transfer($user, array_values($sandbox->rules), $keep ? $sandbox->data : null);
        return [$status, $status === 200 ? $done + ['source' => $sandbox->label] : $done];
    }

    /** @return array<string, mixed> what the lane is shown of a sandbox: its choice, its name, its sets, its rules and its data */
    private static function shown(stdClass $sandbox): array
    {
        $sets = [];
        foreach ($sandbox->rules as $rule) {
            $sets["{$rule->type} · {$rule->area}"] = true;
        }
        return ['choice' => $sandbox->choice, 'label' => $sandbox->label, 'sets' => array_keys($sets), 'rules' => $sandbox->rules, 'data' => $sandbox->data];
    }

    /** A value decoded with its objects kept, as json_decode(..., true) would have decoded it. */
    private static function arrays(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = (array) $value;
        }
        if (is_array($value)) {
            foreach ($value as $key => $inner) {
                $value[$key] = self::arrays($inner);
            }
        }
        return $value;
    }
}
