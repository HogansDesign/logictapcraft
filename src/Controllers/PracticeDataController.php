<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Controllers;

use LogicTapcraft\Access\AccessControlInterface;
use LogicTapcraft\Access\Gate;
use LogicTapcraft\Editor\PracticeCopies;
use LogicTapcraft\Logging\DebugGate;
use LogicTapcraft\Repositories\PracticeData;
use LogicTapcraft\Repositories\PracticeDataRepositoryInterface;
use LogicTapcraft\Repositories\StudentRulesInterface;
use Psr\Log\LoggerInterface;
use stdClass;
use Throwable;

/**
 * The Practice Lane's data source and its imports, with no framework: the host routes these actions of its
 * practice routes here and sends back what handle() returns, as EditorController's. Each data source is the
 * acting user's own (student_email), as their rules are, so each user reads, saves and deletes only theirs.
 *
 *   GET  data    the user's data source: {"data": {...}, "student_email", "updated_by", "updated_at", "created_at"}, or {"data": null}
 *   POST data    {"data": {...}} saves it (creates it, or replaces its data); 422 when it is not a data source
 *   POST import  {"rules": [{...}, ...], "data": {...}} imports the rules as copies: each rule's type and area end
 *                _COPY, and it is saved as the Rule Editor saves it (Editor\PracticeCopies) at the end of that set, in the order given,
 *                never replacing a rule (its id, and who saved it and when, set aside; its sub-rules numbered
 *                under it; 422 with its field errors, and `index`, the rule's place in the list, when one is
 *                refused). The data's values are then added to the user's data source, every value already
 *                there kept (`added`: how many were new). All or nothing: a rule refused, or a data source that
 *                can't be saved, takes the saved rules back out
 *   POST reset   {} deletes everything the user has in the practice store: every rule of theirs, switched on or off,
 *                with its history, and their data source: {"rules": how many, "data": whether they had one}.
 *                No other student's changes. A failure part-way is 500; asked again, it deletes what is left
 *
 * A POST is JSON: one whose Content-Type is not application/json is refused with 415, as the editor's. The access
 * control is asked once a request, however many rules an import saves.
 */
final class PracticeDataController
{
    /** The host's logger behind the gate (DebugGate::gate()). */
    private readonly LoggerInterface $logger;

    /**
     * @param AccessControlInterface $access who is acting (the data source's student, and updated_by), and whether they may use the practice section
     * @param LoggerInterface $logger receives the details of a failed request (the response stays generic); pass a
     *        NullLogger to log nothing
     */
    public function __construct(
        private readonly StudentRulesInterface $rules,
        private readonly PracticeDataRepositoryInterface $data,
        private readonly AccessControlInterface $access,
        LoggerInterface $logger,
    ) {
        $this->logger = DebugGate::gate($logger);
    }

    /**
     * @param string $body the raw JSON request body; empty for GET
     * @return array{0: int, 1: array<string, mixed>} [HTTP status, JSON body]
     */
    public function handle(string $method, string $action, string $body = '', ?string $contentType = null): array
    {
        // The access control is asked inside the try: one that throws is a failure like any other.
        try {
            [$user, $refused] = Gate::check($this->access, AccessControlInterface::PRACTICE);
            if ($refused !== null) {
                return $refused;
            }
            // A data source is the acting user's: one no store can keep as its student is refused before anything is read.
            $student = PracticeData::studentProblem($user);
            if ($student !== null) {
                return [403, ['error' => $student]];
            }
            $method = strtoupper($method);
            if ($method === 'POST' && !self::isJson($contentType)) {
                return [415, ['error' => 'Send the request as JSON: Content-Type: application/json.']];
            }
            return match ([$method, $action]) {
                ['GET', 'data'] => [200, self::shown($this->data->find($user))],
                ['POST', 'data'] => $this->saveData($user, $body),
                ['POST', 'import'] => $this->import($user, $body),
                ['POST', 'reset'] => $this->reset($user, $body),
                default => [404, ['error' => "Unknown practice action: $method $action"]],
            };
        } catch (Throwable $e) {
            $this->logger->error('LogicTapcraft practice data request failed', ['method' => $method, 'action' => $action, 'user' => $user ?? null, 'exception' => $e]);
            return [500, ['error' => 'The practice request failed. The details are in the server log.'] + DebugGate::detail($this->logger, $e)];
        }
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function saveData(string $user, string $body): array
    {
        $input = self::object($body);
        if ($input === null) {
            return [400, ['error' => 'The request body is not a JSON object.']];
        }
        $problem = PracticeData::problem($input->data ?? null);
        if ($problem !== null) {
            return [422, ['error' => $problem]];
        }
        return [200, self::shown($this->data->save($input->data, $user))];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function reset(string $user, string $body): array
    {
        if (self::object($body) === null) {
            return [400, ['error' => 'The request body is not a JSON object.']];
        }
        $done = ['rules' => $this->rules->clearStudent($user), 'data' => $this->data->delete($user)];
        $this->logger->info('LogicTapcraft practice reset: a student\'s rules and data deleted.', ['user' => $user] + $done);
        return [200, $done];
    }

    /** What an import adds to a tap's type and area: a copy is named as one. */
    public const string COPY = PracticeCopies::COPY;

    /** @return array{0: int, 1: array<string, mixed>} */
    private function import(string $user, string $body): array
    {
        $input = self::object($body);
        if ($input === null) {
            return [400, ['error' => 'The request body is not a JSON object.']];
        }
        $rules = $input->rules ?? null;
        if (!is_array($rules) || $rules === [] || array_filter($rules, static fn(mixed $r): bool => !$r instanceof stdClass) !== []) {
            return [400, ['error' => 'Send {"rules": [{...}], "data": {...}}: one rule or more, each a JSON object.']];
        }
        $problem = PracticeData::problem($input->data ?? null);
        if ($problem !== null) {
            return [422, ['error' => $problem]];
        }
        return (new PracticeCopies($this->rules, $this->data, $this->logger))->import($user, array_values($rules), $input->data);
    }

    /**
     * @param array{id: int, student_email: string, data: stdClass, updated_by: string, updated_at: string, created_at: string}|null $held
     * @return array<string, mixed>
     */
    private static function shown(?array $held): array
    {
        if ($held === null) {
            return ['data' => null];
        }
        return ['data' => $held['data'], 'student_email' => $held['student_email'], 'updated_by' => $held['updated_by'], 'updated_at' => $held['updated_at'], 'created_at' => $held['created_at']];
    }

    /** The body decoded with its objects kept ({} stays {}), or null when it is not a JSON object. */
    private static function object(string $body): ?stdClass
    {
        $decoded = json_decode(trim($body), false);
        return $decoded instanceof stdClass ? $decoded : null;
    }

    private static function isJson(?string $contentType): bool
    {
        return $contentType !== null && strtolower(trim(explode(';', $contentType, 2)[0])) === 'application/json';
    }
}
