<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Editor;

use LogicTapcraft\Access\AccessControlInterface;
use LogicTapcraft\Logging\DebugGate;
use LogicTapcraft\Repositories\PracticeData;
use LogicTapcraft\Repositories\PracticeDataRepositoryInterface;
use LogicTapcraft\Repositories\RuleRepositoryInterface;
use LogicTapcraft\Services\Values;
use Psr\Log\LoggerInterface;
use stdClass;
use Throwable;

/**
 * The Practice Lane's two ways of writing rules and data into a student's own, each all or nothing: an import
 * (PracticeDataController's `import`, and a Tapcraft Source's worked rules through PracticeSourcesController) and
 * a sandbox's Transfer a copy (PracticeSandboxController). Every rule is a copy: its type and area end _COPY, and it
 * is saved as the Rule Editor saves it (RuleSaver, the practice section). Each rule is attached to the student's data
 * source.
 *
 *   import    each rule at the end of its copy's set, in the order given, never replacing one; the data's values
 *             added to the student's data source, every value already there kept (`added`: how many were new)
 *   transfer  an upsert: each rule numbered by its place in its set (1 … n, in the order given) and saved over the
 *             copy already at that place, or else added; the data's values replacing the student's, every other
 *             value kept (`replaced`: how many rules replaced one)
 *
 * The student and the data are checked before anything is written (403, 422). A rule refused answers its refusal
 * and `index`, its place in the list; it, a data source that can't be saved or a rule that can't be attached puts
 * every rule back as it was (one added deleted, one replaced saved again as it was) and the student's earlier data
 * source back (one made for this left empty: a store deletes none), then answers the refusal or throws the failure on. A
 * failure in putting back is logged beside it.
 */
final class PracticeCopies
{
    /** What a copy adds to a tap's type and area. */
    public const string COPY = '_COPY';

    /** The host's logger behind the gate (DebugGate::gate()). */
    private readonly LoggerInterface $logger;

    private readonly RuleSaver $saver;

    public function __construct(
        private readonly RuleRepositoryInterface $rules,
        private readonly PracticeDataRepositoryInterface $data,
        LoggerInterface $logger,
    ) {
        $this->logger = DebugGate::gate($logger);
        $this->saver = new RuleSaver($rules, $this->logger, null, AccessControlInterface::PRACTICE);
    }

    /**
     * @param list<stdClass> $rules the rules, decoded with their objects kept
     * @return array{0: int, 1: array<string, mixed>} [HTTP status, JSON body]: 200 with `rules` (each as its save
     *         answered it), `added` and the data source as find() reads it
     */
    public function import(string $user, array $rules, stdClass $data): array
    {
        $refused = self::refusal($user, $data);
        if ($refused !== null) {
            return $refused;
        }
        $added = 0;
        $earlier = $this->data->find($user);
        $merged = self::merged($earlier['data'] ?? new stdClass(), $data, $added);
        $refused = self::refusal($user, $merged);
        if ($refused !== null) {
            return $refused;
        }
        // Each rule at the end of its copy's set, in the order given: the store asked once for each set.
        $ends = [];
        $done = [];
        foreach ($rules as $index => $given) {
            $rule = self::copied($given);
            $key = Values::json([$rule->type ?? null, $rule->area ?? null], JSON_UNESCAPED_UNICODE);
            $ends[$key] ??= is_string($rule->type ?? null) && is_string($rule->area ?? null) ? $this->rules->highestSequence($rule->type, $rule->area) : 0;
            $rule->sequence = $ends[$key] + 1;
            $answer = $this->saved($rule, $user, $index, null, $done);
            if (is_int($answer[0])) {
                return $answer;
            }
            // The next rule goes past where the store put this one, which a rule saved meanwhile may have moved.
            $ends[$key] = (int) $answer[1]['sequence'];
        }
        $held = $this->kept($done, $earlier, $merged, $user);
        return [200, ['rules' => array_column($done, 'rule'), 'added' => $added] + self::shown($held)];
    }

    /**
     * @param list<stdClass> $rules the rules, decoded with their objects kept
     * @return array{0: int, 1: array<string, mixed>} [HTTP status, JSON body]: 200 with `rules`, `replaced` and `data`
     */
    public function transfer(string $user, array $rules, stdClass $data): array
    {
        $refused = self::refusal($user, $data);
        if ($refused !== null) {
            return $refused;
        }
        $earlier = $this->data->find($user);
        $given = self::replaced($earlier['data'] ?? new stdClass(), $data);
        $refused = self::refusal($user, $given);
        if ($refused !== null) {
            return $refused;
        }
        // Each rule numbered by its place in its set, so a set kept as 10, 20, 30 lands on 1, 2, 3 every time; the
        // store read once for the copies already there.
        $held = $this->rules->all();
        $places = [];
        $done = [];
        foreach ($rules as $index => $from) {
            $rule = self::copied($from);
            $key = Values::json([$rule->type ?? null, $rule->area ?? null], JSON_UNESCAPED_UNICODE);
            $rule->sequence = $places[$key] = ($places[$key] ?? 0) + 1;
            $there = array_find($held, static fn(array $r): bool => $r['type'] === ($rule->type ?? null) && $r['area'] === ($rule->area ?? null) && (int) $r['sequence'] === $rule->sequence);
            $was = $there === null ? null : $this->rules->find((int) $there['id']);
            if ($was !== null) {
                $rule->id = (int) $was['id'];
            }
            $answer = $this->saved($rule, $user, $index, $was, $done);
            if (is_int($answer[0])) {
                return $answer;
            }
        }
        $kept = $this->kept($done, $earlier, $given, $user);
        return [200, ['rules' => array_column($done, 'rule'), 'replaced' => count(array_filter($done, static fn(array $d): bool => $d['was'] !== null)), 'data' => $kept['data']]];
    }

    /**
     * Saves one copy. On a refusal or a failure, every rule saved so far is put back; a refusal is answered.
     *
     * @param array<string, mixed>|null $was the rule it replaces, as the store held it; null for one added
     * @param list<array{rule: array<string, mixed>, was: ?array<string, mixed>}> $done what is saved so far
     * @return array{0: int, 1: array<string, mixed>}|array{0: null, 1: array<string, mixed>} the refusal, or [null, the saved rule]
     */
    private function saved(stdClass $rule, string $user, int $index, ?array $was, array &$done): array
    {
        try {
            // The rule read twice: as arrays, for the checks; with its objects kept, so an empty {} stays {}.
            $saved = $this->saver->save(self::arrays($rule), $rule, $user)['rule'];
        } catch (RuleRefused $refused) {
            $this->putBack($done, null, $user);
            return [$refused->status, $refused->body() + ['index' => $index]];
        } catch (Throwable $e) {
            $this->putBack($done, null, $user);
            throw $e;
        }
        $done[] = ['rule' => $saved, 'was' => $was];
        return [null, $saved];
    }

    /**
     * Saves the student's data and attaches every rule to it; a failure puts the rules and the data back.
     *
     * @param list<array{rule: array<string, mixed>, was: ?array<string, mixed>}> $done
     * @param array<string, mixed>|null $earlier the student's data source before, as find() reads it
     * @return array{id: int, student_email: string, data: stdClass, updated_by: string, updated_at: string, created_at: string}
     */
    private function kept(array $done, ?array $earlier, stdClass $data, string $user): array
    {
        $replaced = false;
        try {
            $held = $this->data->save($data, $user);
            $replaced = true;
            foreach ($done as $saved) {
                $this->data->attachRule($user, (int) $saved['rule']['id']);
            }
            return $held;
        } catch (Throwable $e) {
            $this->putBack($done, $replaced ? $earlier['data'] ?? new stdClass() : null, $user);
            throw $e;
        }
    }

    /**
     * Puts every rule saved back as it was, the last first (one added deleted, its set closed up; one replaced saved
     * again as the store held it), and the student's earlier data back when it was replaced ($earlier: empty when they
     * had no data source, null when there is nothing to put back). A failure here is logged; the one that led here is the one answered.
     *
     * @param list<array{rule: array<string, mixed>, was: ?array<string, mixed>}> $done
     */
    private function putBack(array $done, ?stdClass $earlier, string $user): void
    {
        try {
            foreach (array_reverse($done) as $saved) {
                if ($saved['was'] === null) {
                    $this->rules->delete((int) $saved['rule']['id'], $user);
                } else {
                    $this->rules->save($saved['was'], $user);
                }
            }
            if ($earlier !== null) {
                $this->data->save($earlier, $user);
            }
        } catch (Throwable $e) {
            $this->logger->error('LogicTapcraft practice could not put its rules back.', ['user' => $user, 'ids' => array_map(static fn(array $d): int => (int) $d['rule']['id'], $done), 'exception' => $e]);
        }
    }

    /** @return array{0: int, 1: array<string, mixed>}|null 403 for a student no store can keep, 422 for data that is not a data source */
    private static function refusal(string $user, mixed $data): ?array
    {
        $student = PracticeData::studentProblem($user);
        if ($student !== null) {
            return [403, ['error' => $student]];
        }
        $problem = PracticeData::problem($data);
        return $problem === null ? null : [422, ['error' => $problem]];
    }

    /** A copy of a rule: its id, and who saved it and when, set aside; its type and area ending _COPY. */
    private static function copied(stdClass $given): stdClass
    {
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
        return $rule;
    }

    /**
     * The data source kept with the import's values added: every value already there stays as it is, a value it
     * lacks is added (a record's fields one by one, deeper too), and $added counts the values added.
     */
    private static function merged(stdClass $kept, stdClass $given, int &$added): stdClass
    {
        $out = clone $kept;
        foreach (get_object_vars($given) as $name => $value) {
            $name = (string) $name;   // a field named with a number ("0") is read back as an int
            if (!property_exists($out, $name)) {
                $out->$name = $value;
                $added += self::values($value);
            } elseif ($out->$name instanceof stdClass && $value instanceof stdClass) {
                $out->$name = self::merged($out->$name, $value, $added);
            }
        }
        return $out;
    }

    /** The data source with the given values put in: a record's fields one by one, a value replaced, every other kept. */
    private static function replaced(stdClass $kept, stdClass $given): stdClass
    {
        $out = clone $kept;
        foreach (get_object_vars($given) as $name => $value) {
            $out->$name = $value instanceof stdClass && ($out->$name ?? null) instanceof stdClass ? self::replaced($out->$name, $value) : $value;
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
     * @param array{id: int, student_email: string, data: stdClass, updated_by: string, updated_at: string, created_at: string} $held
     * @return array<string, mixed>
     */
    private static function shown(array $held): array
    {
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
}
