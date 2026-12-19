<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Controllers;

use Psr\Log\LoggerInterface;
use LogicTapcraft\Logging\DebugGate;
use LogicTapcraft\Repositories\RuleSourceInterface;
use Throwable;

/**
 * POST /tap-rules: one tap's rows, for the JS engine in the browser (its RuleManager's get_tap_rules, sent
 * by the shipped httpTransport to endpoints.tapRules). The body is {"type": …, "area": …}; the rows are those
 * of that exact (type, area), as stored, read from where the host says (Services::tapRules(): the rule cache
 * first when the config switches it on, else the rule store). The browser never learns which. The host's
 * route checks who is asking first.
 *
 * The answer is the standard envelope {success, data, error, error_code}: data the rows ([] for a set with no
 * rules). A body that is not {"type": text, "area": text} is 422 VALIDATION_ERROR; a store that can't be read
 * is 503 RULES_UNAVAILABLE, its cause only in the log. The engine then answers that evaluation with
 * engine_error and the adopter's path goes on, unchecked, as when any tap's rules can't be loaded.
 */
final class TapRulesController
{
    /** The host's logger behind the gate (DebugGate::gate()). */
    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly RuleSourceInterface $rules,
        LoggerInterface $logger,
    ) {
        $this->logger = DebugGate::gate($logger);
    }

    /**
     * @param string|array<string, mixed> $input the request body: its raw JSON text, or decoded
     * @return array{int, array{success: bool, data: mixed, error: ?string, error_code: ?string}} HTTP status, envelope
     */
    public function handle(string|array $input): array
    {
        if (is_string($input)) {
            $text = trim($input);
            $input = $text === '' ? null : json_decode($text, true);
        }
        if (!is_array($input) || !is_string($input['type'] ?? null) || !is_string($input['area'] ?? null)) {
            return [422, self::envelope(null, 'Send {"type": …, "area": …}: the Tap Rules asked for, both text.', 'VALIDATION_ERROR')];
        }
        ['type' => $type, 'area' => $area] = $input;
        try {
            $rows = $this->rules->tapRules($type, $area);
        } catch (Throwable $e) {
            $this->logger->error('A tap\'s rules could not be read for the browser.', ['type' => $type, 'area' => $area, 'exception' => $e]);
            return [503, self::envelope(null, "The Tap Rules $type · $area could not be loaded; the cause is in the server log.", 'RULES_UNAVAILABLE')];
        }
        return [200, self::envelope($rows)];
    }

    /** @return array{success: bool, data: mixed, error: ?string, error_code: ?string} */
    private static function envelope(mixed $data, ?string $error = null, ?string $code = null): array
    {
        return ['success' => $error === null, 'data' => $data, 'error' => $error, 'error_code' => $code];
    }
}
