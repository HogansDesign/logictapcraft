<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Controllers;

use DateTimeImmutable;
use LogicTapcraft\Exceptions\DataSourceException;
use LogicTapcraft\Hits\PurgeFailedException;
use LogicTapcraft\Hits\RuleHitsInterface;
use LogicTapcraft\Hits\Run;
use LogicTapcraft\Logging\DebugGate;
use Psr\Log\LoggerInterface;
use stdClass;
use LogicTapcraft\Repositories\RuleSourceInterface;
use LogicTapcraft\Services\DataSourceService;
use LogicTapcraft\Services\EvaluationMethod;
use LogicTapcraft\Services\JsonData;
use LogicTapcraft\Services\LogicTapcraftService;
use Throwable;

/**
 * Server-side evaluation, framework-agnostic: a host mounts handle() at `POST /evaluate`.
 * The host's route checks who is asking first: an evaluation loads the sources it names and runs the host's handlers.
 *
 *   {"type": "FORM_LOAD", "area": "SOLAR_APPLICATION",
 *    "data_sources": {"request": {"amount": 6}},              registered as given
 *    "load": {"lender": {"foreign_key": "copperleaf"}}}         fetched through DataSourceService first
 *
 * A source the host registered is had only through load (its validate() first): data_sources naming one
 * is a VALIDATION_ERROR, so a caller never stands in for it. data_sources carries what is being checked.
 *
 * 1. load the data (rules depend on data sources), 2. fetch the Tap Rules by (type, area), 3. evaluate.
 * The answer is data: the result shape, in the API's envelope. What it means is the caller's to decide.
 *
 * engine_error says what could not be done in words the engine chose: a cause from outside it (a
 * database error, a failed fetch) goes to the logger, never to the caller. Each log message is fixed
 * text: the type, area, source and counts go in the PSR-3 context, so a caller's text is never part of
 * a message (no placeholder of its own expanded, no line break of its own) and each kind of line
 * groups as one.
 *
 * $reactionHandlers are the host's call reaction handlers (name => fn(reaction, dataSources)), handed to
 * LogicTapcraftService for every evaluation; none is built in. Each triggered call reports
 * its receipts in the result's reactions; none changes the verdict.
 *
 * Given a recorder ($hits, Services::phpHits()), each evaluation is recorded as a run once its result is computed,
 * before handle() returns (so within the request's time), timed from before its data sources are loaded: the engine
 * times each rule, this records. A record that fails is a
 * WARNING and the answer stands. Tap Rules that could not be loaded, or evaluated, at all is no run.
 *
 * Pass the request body as its raw JSON text. It is decoded twice: as arrays, for the checks; with
 * objects kept, for the data the rules read, so an empty {} in data_sources stays an object (exists
 * passes on it, as in the browser). A body already decoded with json_decode(..., true) works too, but
 * its {} has become [], which reads as nothing.
 */
final class EvaluationController
{
    /** The host's logger behind the gate (DebugGate::gate()). */
    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly RuleSourceInterface $rules,
        private readonly DataSourceService $dataSources,
        LoggerInterface $logger,
        private readonly ?DateTimeImmutable $now = null,
        /** @var array<string, callable(array<string, mixed>, array<string, mixed>): void> */
        private readonly array $reactionHandlers = [],
        private readonly ?RuleHitsInterface $hits = null,
    ) {
        $this->logger = DebugGate::gate($logger);
    }

    /**
     * @param string|array<string, mixed> $input the request body: its raw JSON text, or decoded
     * @return array{int, array{success: bool, data: mixed, error: ?string, error_code: ?string}} HTTP status, envelope
     */
    public function handle(string|array $input): array
    {
        [$input, $kept] = self::decode($input);
        if ($input === null) {
            return [422, self::envelope(null, 'The request body is not a JSON object.', 'VALIDATION_ERROR')];
        }
        return $this->answer($input, $kept);
    }

    /**
     * @param array<string, mixed> $input the request, decoded as arrays (what is checked)
     * @param mixed $kept the same request with objects kept (what the rules read)
     * @return array{int, array{success: bool, data: mixed, error: ?string, error_code: ?string}}
     */
    private function answer(array $input, mixed $kept): array
    {
        $errors = $this->validate($input);
        if ($errors !== []) {
            return [422, self::envelope(null, implode(' ', $errors), 'VALIDATION_ERROR')];
        }
        $given = $kept instanceof stdClass && ($kept->data_sources ?? null) instanceof stdClass
            ? (array) $kept->data_sources
            : $input['data_sources'] ?? [];
        return [200, self::envelope($this->evaluate($input['type'], $input['area'], $given, $input['load'] ?? []))];
    }

    /**
     * The body as arrays, for the checks, and with objects kept, for the data. A decoded body is both.
     *
     * @param string|array<string, mixed> $input
     * @return array{?array<string, mixed>, mixed} [null, null] when the text is not a JSON object
     */
    private static function decode(string|array $input): array
    {
        if (is_array($input)) {
            return [$input, $input];
        }
        $text = trim($input);
        $arrays = $text === '' ? [] : json_decode($text, true);
        if (!is_array($arrays) || ($arrays !== [] && array_is_list($arrays))) {
            return [null, null];
        }
        return [$arrays, $text === '' ? null : json_decode($text, false)];
    }

    /**
     * One evaluation. Never throws: a data source that can't answer, or a tap's rules that won't load,
     * is a result with engine_error (the rails were down), never a verdict.
     *
     * @param array<string, mixed> $given source name => data, registered as given
     * @param array<string, array<string, mixed>> $load source name => criteria, fetched first
     * @return array<string, mixed> the result shape
     */
    public function evaluate(string $type, string $area, array $given = [], array $load = []): array
    {
        $started = hrtime(true);
        // A source that can't be loaded (no record, down, refused) takes out only the rules that read it.
        $data = $given;
        $unavailable = [];
        $loaded = [];
        foreach ($load as $name => $criteria) {
            try {
                $data[$name] = $this->dataSources->load((string) $name, $criteria);
                $loaded[] = (string) $name;
            } catch (DataSourceException $e) {
                $unavailable[(string) $name] = $e->unavailable($criteria);
                // What it was asked with (a record's key), the source's detail and the exception (its message
                // may name the record) are data: DEBUG only.
                $this->logger->debug('A data source could not be loaded: what it was asked with.',
                    ['type' => $type, 'area' => $area, 'source' => (string) $name, 'criteria' => $criteria, 'detail' => $unavailable[(string) $name]['detail'] ?? null, 'exception' => $e]);
                $this->logger->error('A data source could not be loaded; the rules that read it drop out.',
                    ['type' => $type, 'area' => $area, 'source' => (string) $name, 'reason' => $e->reason]);
            }
        }

        try {
            $rows = $this->rules->tapRules($type, $area);
        } catch (Throwable $e) {
            // The one line both ports write when nothing was checked, so an alert on UNCHECKED sees either.
            // Tapcraft's own words (a rule file that is not one) are said; a foreign error's (a database's) never are, debug or not.
            $reason = LogicTapcraftService::failureDetail($e, "Tap Rules $type · $area could not be loaded; the cause is in the server log.", false);
            $this->logger->error('LogicTapcraft could not evaluate: proceeding UNCHECKED.', ['type' => $type, 'area' => $area, 'message' => $reason, 'exception' => $e]);
            return LogicTapcraftService::engineUnevaluated($reason);
        }
        // The rows go to the engine as stored: a row Rule refuses drops out of the set alone.
        $engine = new LogicTapcraftService(new EvaluationMethod($this->logger, $this->now), $this->logger, $rows, $data, $this->reactionHandlers, $unavailable, ['type' => $type, 'area' => $area], $loaded,
            timed: $this->hits !== null);
        $result = $engine->runEvaluation();
        $this->record($type, $area, $result, $started, $engine->ruleElapsedUs());

        $this->logger->info('Tap Rules evaluated.', ['type' => $type, 'area' => $area,
            'success' => $result['success'], 'conclusion_by' => $result['conclusion_by'] ?? null,
            'rules' => count($result['evaluations']), 'warnings' => count($result['warnings'])]
            + (isset($result['engine_error']) ? ['engine_error' => $result['engine_error']['message']] : []));

        return $result;
    }

    /**
     * Hands the run to the recorder, when there is one and the engine could evaluate the set: its verdict, its time
     * from $started (hrtime) and each parent rule's. Never throws: a record that fails is a WARNING, the words the JS
     * engine writes, and the result stands.
     *
     * @param array<string, mixed> $result
     * @param array<int, int> $ruleElapsedUs
     */
    private function record(string $type, string $area, array $result, int $started, array $ruleElapsedUs): void
    {
        if ($this->hits === null || ($result['conclusion_by'] ?? null) === 'engine') {
            return;
        }
        try {
            $this->hits->record(new Run($type, $area, 'php', $result, min(Run::MOST_US, max(0, intdiv(hrtime(true) - $started, 1000))), $ruleElapsedUs));
        } catch (PurgeFailedException $e) {
            $this->logger->warning('Old rule hits could not be cleared; the run was recorded, and the next purge tries again.', ['type' => $type, 'area' => $area, 'exception' => $e]);
        } catch (Throwable $e) {
            $this->logger->warning('Rule hits could not be recorded; the verdict stands.', [
                'type' => $type, 'area' => $area, 'message' => LogicTapcraftService::failureDetail($e, 'the run could not be recorded', DebugGate::on($this->logger)), 'exception' => $e,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return list<string>
     */
    private function validate(array $input): array
    {
        $errors = [];
        foreach (['type', 'area'] as $key) {
            if (!is_string($input[$key] ?? null) || trim($input[$key]) === '') {
                $errors[] = "\"$key\" is required.";
            }
        }
        $given = $input['data_sources'] ?? [];
        $load = $input['load'] ?? [];
        if (!is_array($given) || ($given !== [] && array_is_list($given))) {
            $errors[] = '"data_sources" must be an object of source name => data.';
        }
        if (!is_array($load) || ($load !== [] && array_is_list($load))) {
            $errors[] = '"load" must be an object of source name => criteria.';
        } else {
            foreach ($load as $name => $criteria) {
                if (!is_array($criteria) || ($criteria !== [] && array_is_list($criteria))) {
                    $errors[] = "\"load.$name\" must be an object of criteria.";
                } elseif (($problem = JsonData::problem($criteria, "load.$name")) !== null) {
                    // Criteria are JSON, as a source's answer is (1e400 reads as INF): refused here, before any
                    // source is asked, never echoed in an answer JSON can't carry. load() in the JS engine says the same.
                    $errors[] = "$problem.";
                }
                if (is_array($given) && array_key_exists($name, $given)) {
                    $errors[] = "\"$name\" is both given and loaded; send it one way.";
                }
            }
        }
        // A registered source is had only through load(), its validate() first: a caller never stands in for it.
        if (is_array($given) && is_array($load)) {
            foreach (array_keys($given) as $name) {
                if (!array_key_exists($name, $load) && $this->dataSources->has((string) $name)) {
                    $errors[] = "\"$name\" is a registered data source: ask for it in \"load\", never send its data.";
                }
            }
        }
        return $errors;
    }

    /** @return array{success: bool, data: mixed, error: ?string, error_code: ?string} */
    private static function envelope(mixed $data, ?string $error = null, ?string $code = null): array
    {
        return ['success' => $error === null, 'data' => $data, 'error' => $error, 'error_code' => $code];
    }
}
