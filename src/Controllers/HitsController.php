<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Controllers;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use stdClass;
use LogicTapcraft\Hits\PurgeFailedException;
use LogicTapcraft\Hits\RuleHitsInterface;
use LogicTapcraft\Hits\Run;
use LogicTapcraft\Logging\DebugGate;
use Throwable;

/**
 * POST /hits: one run of an engine outside PHP, recorded: the JS engine's in the browser (the shipped httpTransport sends it to
 * endpoints.hits when the JS config's hits is on). The body is the run as the engine finished it, as JSON
 * (Content-Type: application/json, so another site cannot send it without a CORS preflight):
 *
 *   {"type": "FORM_LOAD", "area": "SOLAR_APPLICATION", "result": {…the result, as returned…},
 *    "elapsed_us": 1250, "rule_elapsed_us": {"1": 40, "2": 300}}
 *
 * recorded as a Run of port js (its hits; the result itself is never kept). Another engine, built to the engine
 * contract, sends the same with its own name, "port": "python"; never php, whose engine records its own runs. The host's route checks who is asking
 * first, as for the Tap Rules (the demo section, in the starter code). A run is only as true as whoever sent
 * it: what it says it decided is what is recorded, but only against rules of the set it names.
 *
 * The answer is the standard envelope {success, data, error, error_code}: data {"hits": n}, the hits recorded. With
 * no recorder (the config has no hits) it is 404 HITS_OFF, so the page stops sending; a body not labelled JSON is
 * 415 NOT_JSON; a body that is not a run, or names a rule that is not of its set, is 422 VALIDATION_ERROR, naming
 * what is wrong; a record that fails is 503 HITS_UNAVAILABLE, its cause only in the log. None of them changes
 * anything the page decided.
 */
final class HitsController
{
    /** The host's logger behind the gate (DebugGate::gate()). */
    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly ?RuleHitsInterface $hits,
        LoggerInterface $logger,
    ) {
        $this->logger = DebugGate::gate($logger);
    }

    /**
     * @param string $input the request body, its raw JSON text
     * @param string|null $contentType the request's Content-Type: application/json, or the run is refused
     * @return array{int, array{success: bool, data: mixed, error: ?string, error_code: ?string}} HTTP status, envelope
     */
    public function handle(string $input, ?string $contentType): array
    {
        if ($this->hits === null) {
            return [404, self::envelope(null, 'Rule hits are off: the config has no hits.', 'HITS_OFF')];
        }
        if ($contentType === null || strtolower(trim(explode(';', $contentType, 2)[0])) !== 'application/json') {
            return [415, self::envelope(null, 'Send the run as JSON: Content-Type: application/json.', 'NOT_JSON')];
        }
        $text = trim($input);
        // Read as objects first, so the shape checked here tells a list from an object ({"0": 4} is an object, {} is no
        // list of evaluations); the result is read as arrays only after.
        $body = $text === '' ? null : json_decode($text, false);
        if (!$body instanceof stdClass) {
            return [422, self::envelope(null, 'Send the run as a JSON object: {"type", "area", "result", "elapsed_us", "rule_elapsed_us"}.', 'VALIDATION_ERROR')];
        }
        $missing = array_values(array_diff(['type', 'area', 'result', 'elapsed_us', 'rule_elapsed_us'], array_keys(get_object_vars($body))));
        if ($missing !== []) {
            return [422, self::envelope(null, 'The run is missing ' . implode(', ', $missing) . '.', 'VALIDATION_ERROR')];
        }
        if (!is_string($body->type) || !is_string($body->area) || !$body->result instanceof stdClass || !$body->rule_elapsed_us instanceof stdClass) {
            return [422, self::envelope(null, 'The run\'s type and area are text, and its result and rule_elapsed_us are objects.', 'VALIDATION_ERROR')];
        }
        $port = property_exists($body, 'port') ? $body->port : 'js';
        if (!is_string($port)) {
            return [422, self::envelope(null, 'Invalid run port: ' . json_encode($port) . ' is not text.', 'VALIDATION_ERROR')];
        }
        if ($port === 'php') {
            return [422, self::envelope(null, 'Invalid run port: "php" is the PHP engine\'s, which records its own runs. Send your engine\'s name, or leave it out for the JavaScript engine\'s.', 'VALIDATION_ERROR')];
        }
        $times = [];
        foreach (get_object_vars($body->rule_elapsed_us) as $sequence => $us) {
            if (preg_match('/^[1-9][0-9]{0,2}$/D', (string) $sequence) !== 1) {
                return [422, self::envelope(null, 'Invalid run rule_elapsed_us: ' . json_encode((string) $sequence) . ' is not a parent rule\'s sequence (1 to 999).', 'VALIDATION_ERROR')];
            }
            $times[(int) $sequence] = $us;
        }
        if (get_object_vars($body->result) === [] || !is_array($body->result->evaluations ?? null)) {
            return [422, self::envelope(null, 'Invalid run result: it is not an evaluation\'s result (no success true or false, or no list of evaluations)', 'VALIDATION_ERROR')];
        }
        if (!is_int($body->elapsed_us)) {
            return [422, self::envelope(null, 'Invalid run elapsed_us: ' . json_encode($body->elapsed_us) . ' (whole microseconds, 0 to ' . Run::MOST_US . ')', 'VALIDATION_ERROR')];
        }
        try {
            /** @var array<mixed> $result every object an array: the run reads the result, never keeps it */
            $result = self::arrays($body->result);
            $run = new Run($body->type, $body->area, $port, $result, $body->elapsed_us, $times);
            $this->hits->record($run);
        } catch (InvalidArgumentException $e) {
            return [422, self::envelope(null, $e->getMessage(), 'VALIDATION_ERROR')];
        } catch (PurgeFailedException $e) {
            $this->logger->warning('Old rule hits could not be cleared; the run was recorded, and the next purge tries again.', ['type' => $body->type, 'area' => $body->area, 'port' => $port, 'exception' => $e]);
        } catch (Throwable $e) {
            $this->logger->warning('Rule hits could not be recorded; the verdict stands.', ['type' => $body->type, 'area' => $body->area, 'port' => $port, 'exception' => $e]);
            return [503, self::envelope(null, 'The run could not be recorded; the cause is in the server log.', 'HITS_UNAVAILABLE')];
        }
        return [200, self::envelope(['hits' => count($run->hits())])];
    }

    /** A decoded value with every object an array ({} is []). */
    private static function arrays(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }
        return is_array($value) ? array_map(self::arrays(...), $value) : $value;
    }

    /** @return array{success: bool, data: mixed, error: ?string, error_code: ?string} */
    private static function envelope(mixed $data, ?string $error = null, ?string $code = null): array
    {
        return ['success' => $error === null, 'data' => $data, 'error' => $error, 'error_code' => $code];
    }
}
