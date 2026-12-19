<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Controllers;

use LogicTapcraft\Access\AccessControlInterface;
use LogicTapcraft\Access\Gate;
use LogicTapcraft\Editor\RuleRefused;
use LogicTapcraft\Editor\RuleSaver;
use LogicTapcraft\Logging\DebugGate;
use LogicTapcraft\Repositories\PracticeData;
use LogicTapcraft\Repositories\PracticeDataRepositoryInterface;
use LogicTapcraft\Repositories\RuleRepositoryInterface;
use LogicTapcraft\Services\Values;
use Psr\Log\LoggerInterface;
use stdClass;
use Throwable;

/**
 * The Practice Lane's data source and its imports, with no framework: the host routes these actions of its
 * practice routes here and sends back what handle() returns, as EditorController's. Each data source is the
 * acting user's own (student_email), so each user reads and saves only theirs.
 *
 *   GET  data    the user's data source: {"data": {...}, "student_email", "updated_by", "updated_at", "created_at"}, or {"data": null}
 *   POST data    {"data": {...}} saves it (creates it, or replaces its data); 422 when it is not a data source
 *   POST import  {"rules": [{...}, ...], "data": {...}} imports the rules as copies: each rule's type and area end
 *                _COPY, and it is saved as the Rule Editor saves it (RuleSaver) at the end of that set, in the order given,
 *                never replacing a rule (its id, and who saved it and when, set aside; its sub-rules numbered
 *                under it; 422 with its field errors, and `index`, the rule's place in the list, when one is
 *                refused). The data's values are then added to the user's data source, every value already
 *                there kept (`added`: how many were new), and each rule is attached to it. All or nothing:
 *                a rule refused, or a data source that can't be saved or have the rules attached, takes the
 *                saved rules back out and puts the user's earlier data source back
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
        private readonly RuleRepositoryInterface $rules,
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

    /** What an import adds to a tap's type and area: a copy is named as one. */
    public const string COPY = '_COPY';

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

        // Each rule at the end of its copy's set, in the order given: the sequence past the last there is, the
        // store asked once for each set the import writes into (a type or area that is not text, the editor refuses).
        $ends = [];
        $saver = new RuleSaver($this->rules, $this->logger, null, AccessControlInterface::PRACTICE);
        $saved = [];
        foreach ($rules as $index => $given) {
            $rule = clone $given;
            foreach (['id', 'created_at', 'updated_at', 'updated_by', 'practice_data_id'] as $key) {
                unset($rule->$key);
            }
            if (is_string($rule->type ?? null)) {
                $rule->type .= self::COPY;
            }
            if (is_string($rule->area ?? null)) {
                $rule->area .= self::COPY;
            }
            $key = Values::json([$rule->type ?? null, $rule->area ?? null], JSON_UNESCAPED_UNICODE);
            $ends[$key] ??= is_string($rule->type ?? null) && is_string($rule->area ?? null) ? $this->rules->highestSequence($rule->type, $rule->area) : 0;
            $rule->sequence = $ends[$key] + 1;
            try {
                // The rule as the editor's body reads it twice: as arrays, for the checks; with its objects kept,
                // so an empty {} stays {} in what is stored.
                $answer = $saver->save(self::arrays($rule), $rule, $user);
            } catch (RuleRefused $refused) {
                $this->takeBack($saved, null, $user);
                return [$refused->status, $refused->body() + ['index' => $index]];
            } catch (Throwable $e) {
                // A failure, not a refusal (the store down): the rules saved so far taken back out all the same.
                $this->takeBack($saved, null, $user);
                throw $e;
            }
            // The next rule goes past where the store put this one, which a rule saved meanwhile may have moved
            // from where it asked.
            $ends[$key] = (int) $answer['rule']['sequence'];
            $saved[] = $answer['rule'];
        }

        // The data next, every rule attached to it: a failure takes the rules back out and puts the user's
        // earlier data source back, so the store is as it was.
        $earlier = $this->data->find($user);
        $added = 0;
        $merged = self::merged($earlier['data'] ?? new stdClass(), $input->data, $added);
        $replaced = false;
        try {
            $data = $this->data->save($merged, $user);
            $replaced = true;
            foreach ($saved as $rule) {
                $this->data->attachRule($user, (int) $rule['id']);
            }
        } catch (Throwable $e) {
            $this->takeBack($saved, $replaced ? $earlier : null, $user);
            throw $e;
        }

        // Each rule as its save answered it: attaching it to the data source changes nothing of the rule.
        return [200, ['rules' => $saved, 'added' => $added] + self::shown($data)];
    }

    /**
     * The data source kept with the import's values added: every value already there stays as it is, a value
     * it lacks is added (a record's fields one by one, deeper too), and $added counts the values added.
     */
    private static function merged(stdClass $kept, stdClass $given, int &$added): stdClass
    {
        $out = clone $kept;
        foreach (get_object_vars($given) as $name => $value) {
            if (!property_exists($out, $name)) {
                $out->$name = $value;
                $added += self::values($value);
            } elseif ($out->$name instanceof stdClass && $value instanceof stdClass) {
                $out->$name = self::merged($out->$name, $value, $added);
            }
        }
        return $out;
    }

    /** How many values a field holds: one, or a record's values, counted deeper. */
    private static function values(mixed $value): int
    {
        if (!$value instanceof stdClass) {
            return 1;
        }
        $n = 0;
        foreach (get_object_vars($value) as $field) {
            $n += self::values($field);
        }
        return $n;
    }

    /**
     * Deletes the rules import() saved, the last first (each set closed up with it), after a rule was refused or
     * the data could not be saved or have them attached; and saves the user's earlier data source again when
     * the save replaced it ($earlier: null when there is nothing to put back). The failure that led here is
     * the one answered: one in taking back is logged beside it.
     *
     * @param list<array<string, mixed>> $saved
     * @param array<string, mixed>|null $earlier the user's data source before import(), as find() reads it, to put back
     */
    private function takeBack(array $saved, ?array $earlier, string $user): void
    {
        try {
            foreach (array_reverse($saved) as $rule) {
                $this->rules->delete((int) $rule['id'], $user);
            }
            if ($earlier !== null) {
                $this->data->save($earlier['data'], $user);
            }
        } catch (Throwable $e) {
            $this->logger->error('LogicTapcraft practice import could not take back its rules.', ['user' => $user, 'ids' => array_map(static fn(array $r): int => (int) $r['id'], $saved), 'exception' => $e]);
        }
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

    /**
     * A value decoded with its objects kept, as json_decode(..., true) would have decoded it: every object an array
     * ({"0": 180} the list [180], as PHP turns a number's text key into the number), nothing else changed.
     */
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
