<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Editor;

use Closure;
use Exception;
use LogicTapcraft\Access\AccessControlInterface;
use LogicTapcraft\Logging\DebugGate;
use LogicTapcraft\Models\Rule;
use LogicTapcraft\Repositories\RuleRepositoryInterface;
use LogicTapcraft\Repositories\WriteConflictException;
use LogicTapcraft\Services\Values;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use stdClass;
use Throwable;

/**
 * A rule saved or deleted as the Rule Editor saves and deletes it, for any caller: the editor
 * (EditorController), the rule API (RuleApiController) and the Practice Lane's import (PracticeDataController)
 * each ask the host's access control once, then call this, and answer with what it returns or refuses in their
 * own form. It asks no access control itself: whoever calls it has, and names the user who acts.
 *
 * save() reads the rule as the editor's form sends it (decoded as arrays, and, when the body was text, decoded
 * again with its objects kept, so an empty {} the author wrote is stored as {}): its text trimmed, its sub-rules
 * numbered in their order (5.1, 5.2, …), the reserved sets kept closed to the rules section, every field
 * checked (RuleValidator), and the rule as it would be stored read by the engine (Rule::fromArray()); then
 * placed (RuleRepositoryInterface::place(): with makeRoom the editor's move, else a place taken or past the end
 * sends it to the end), once more after a WriteConflictException, which stored nothing. It answers {rule,
 * renumbered, shifted} as the editor's save does. delete() refuses an active rule and closes up its set,
 * answering {deleted, shifted}. Each logs what it did, and runs the host's change hook, whose failure is
 * logged and answered as a warning: the change is already stored.
 *
 * A refusal is a RuleRefused (an InvalidArgumentException), thrown before anything is written; anything else
 * a store throws is a failure, passed on.
 */
final class RuleSaver
{
    private readonly RuleValidator $validator;

    private readonly ReservedSets $reserved;

    /** The host's logger behind the gate (DebugGate::gate()). */
    private readonly LoggerInterface $logger;

    /**
     * @param LoggerInterface $logger receives every save and delete, a retried save and a failing change hook
     * @param (Closure(string $event, array<string, mixed> $rule, ?array<string, mixed> $previous): void)|null $onChange
     *        called after a save or delete with the rule and its state before the change (null for a new rule)
     * @param string $section the section the caller acts for: rules (the reserved sets closed unless opened), or
     *        practice (the Practice Lane's store, its own)
     * @param ReservedSets|null $reserved the reserved sets (Services::reserved()); null is the shipped prefix, LTC_, closed
     */
    public function __construct(
        private readonly RuleRepositoryInterface $repository,
        LoggerInterface $logger,
        private readonly ?Closure $onChange = null,
        private readonly string $section = AccessControlInterface::RULES,
        ?ReservedSets $reserved = null,
    ) {
        $this->logger = DebugGate::gate($logger);
        $this->validator = new RuleValidator($repository);
        $this->reserved = $reserved ?? new ReservedSets();
    }

    /** The reserved sets this saver keeps closed, as the editor shows them. */
    public function reserved(): ReservedSets
    {
        return $this->reserved;
    }

    /** Whether this section keeps authors out of the reserved sets: the rules section; the practice store is the lane's own. */
    public function gated(): bool
    {
        return $this->section === AccessControlInterface::RULES;
    }

    /**
     * @param mixed $rule the rule decoded as arrays
     * @param stdClass|null $asObjects the same rule decoded with its objects kept, when the body came as text
     * @param string $user who is saving: written to updated_by
     * @param bool $makeRoom the editor's move: the rule takes the place typed and the rest move along
     * @return array{rule: array<string, mixed>, renumbered: list<array<string, mixed>>, shifted: list<array<string, mixed>>, warning?: string}
     * @throws RuleRefused when the rule is not saved, nothing written
     */
    public function save(mixed $rule, ?stdClass $asObjects, string $user, bool $makeRoom = false): array
    {
        if (!is_array($rule)) {
            throw new RuleRefused(400, 'Send {"rule": {...}}.');
        }
        if (($rule['id'] ?? null) !== null && self::id($rule['id']) === null) {
            // Never read loosely: "12abc" must not update rule 12, "abc" or -5 must not insert a new rule, and
            // 20 digits must not be cut down to the largest int.
            throw new RuleRefused(400, 'A rule id is a whole number of 1 or more; leave it out for a new rule.');
        }

        $rule = self::normalize($rule, $asObjects);
        $previous = isset($rule['id']) && $rule['id'] > 0 ? $this->repository->find($rule['id']) : null;
        // Its sub-rules numbered here; its own place is the repository's to keep (place()).
        $renumbered = self::numberSubRules($rule);
        if (isset($rule['id']) && $rule['id'] > 0 && $previous === null) {
            throw new RuleRefused(404, "Rule {$rule['id']} does not exist.");
        }
        $closed = $this->closedTo($rule, $previous);
        if ($closed !== []) {
            throw new RuleRefused(422, 'This rule is in a reserved set, which is not changed here.', 'RESERVED', $closed);
        }

        $errors = $this->validator->validate($rule);
        $toStore = self::withSubSequences(self::keepObjects($rule, $asObjects), $rule);
        if ($errors === []) {
            // The checks read the body decoded as arrays, where {"0": 180} is the list [180]; what is
            // stored keeps it an object. The engine reads what is stored, so that is what must pass.
            try {
                Rule::fromArray($toStore);
            } catch (Exception $e) {
                $errors = ['rule' => 'As it would be stored, the engine refuses this rule: ' . $e->getMessage()];
            }
        }
        if ($errors !== []) {
            throw new RuleRefused(422, 'The rule has problems to fix before it can be saved.', null, $errors);
        }

        try {
            $placed = $this->place($toStore, $user, $makeRoom);
        } catch (WriteConflictException $e) {
            // Another save reached the set at the same moment, and nothing of this one was stored: placed once
            // more, among the rules as they now are. Any other failure is answered as one, never retried: it may
            // have stored the rule (a commit whose answer was lost), and a second place would add it twice.
            $this->logger->warning('LogicTapcraft editor save failed; it is tried once more.', ['section' => $this->section, 'type' => $toStore['type'] ?? null, 'area' => $toStore['area'] ?? null, 'sequence' => $toStore['sequence'] ?? null, 'user' => $user, 'exception' => $e]);
            $placed = $this->place($toStore, $user, $makeRoom);
        }
        $saved = $placed['rule'];
        $typed = (int) $toStore['sequence'];
        $where = "{$saved['type']} · {$saved['area']}";
        $why = match ($placed['placed']) {
            'taken' => "Sequence $typed is taken in $where; saved as {$saved['sequence']}.",
            'past_end' => "Sequence $typed is past the end of $where; saved as {$saved['sequence']}.",
            default => null,
        };
        if ($why !== null) {
            // Its sub-rules went with it: each one renumbered is named where it now is (5.2 under rule 7 is 7.2).
            $renumbered = [['field' => 'sequence', 'from' => $typed, 'to' => $saved['sequence'], 'message' => $why],
                ...self::underSavedParent($renumbered, (int) $saved['sequence'])];
        }

        $this->logger->info('LogicTapcraft rule saved.', ['section' => $this->section, 'id' => $saved['id'], 'type' => $saved['type'], 'area' => $saved['area'], 'sequence' => $saved['sequence'], 'user' => $user]);
        return ['rule' => $saved, 'renumbered' => $renumbered, 'shifted' => $placed['shifted']] + $this->notifyChange('save', $saved, $previous);
    }

    /**
     * Refuses the delete of a rule in a reserved set (to the rules section, unless the config opens them), or one
     * switched on.
     *
     * @param array<string, mixed> $rule
     * @throws RuleRefused when the rule is not to be deleted
     */
    private function refuseDelete(int $id, array $rule): void
    {
        if ($this->gated() && $this->reserved->closed($rule['type'] ?? null, $rule['area'] ?? null)) {
            throw new RuleRefused(403, "Rule $id is in {$rule['type']} · {$rule['area']}, a reserved set (its type or area starts {$this->reserved->prefix}): it is not deleted here.", 'RESERVED');
        }
        if ((int) $rule['active'] === 1) {
            throw new RuleRefused(409, "Rule $id is active. Switch it off before deleting it.");
        }
    }

    /**
     * The rule placed by the store, whose refusal of what was asked (a full set: Numbering), on the first try or the
     * one after a conflict, is a RuleRefused: it wrote nothing, and no retry would change it.
     *
     * @param array<string, mixed> $toStore
     * @return array{rule: array<string, mixed>, shifted: list<array{id: int, type: string, area: string, from: int, to: int}>, placed: ?string}
     * @throws RuleRefused when the store refuses the place asked
     */
    private function place(array $toStore, string $user, bool $makeRoom): array
    {
        try {
            return $this->repository->place($toStore, $user, $makeRoom);
        } catch (InvalidArgumentException $e) {
            throw new RuleRefused(422, 'The rule has problems to fix before it can be saved.', null, ['sequence' => $e->getMessage()]);
        }
    }

    /**
     * @param string $user who is deleting: written to updated_by of every rule its set's closing up moves
     * @return array{deleted: int, shifted: list<array<string, mixed>>, warning?: string}
     * @throws RuleRefused when the rule is not deleted, nothing written
     */
    public function delete(int $id, string $user): array
    {
        $rule = $this->repository->find($id);
        if ($rule === null) {
            throw new RuleRefused(404, "Rule $id does not exist.");
        }
        $this->refuseDelete($id, $rule);
        // The rules after it move to close the gap, in the same unit, and record who moved them. The checks are made
        // again there, of the rule as the store holds it: another author may have switched it on, or moved it into a
        // reserved set, since it was read above.
        $shifted = $this->repository->delete($id, $user, function (array $held) use ($id, &$rule): void {
            $this->refuseDelete($id, $held);
            $rule = $held;
        });
        if ($shifted === null) {
            // Another author deleted it after it was read here: nothing was deleted, so nothing is answered as one.
            throw new RuleRefused(404, "Rule $id does not exist.");
        }
        $this->logger->info('LogicTapcraft rule deleted.', ['section' => $this->section, 'id' => $id, 'type' => $rule['type'], 'area' => $rule['area'], 'sequence' => $rule['sequence'], 'user' => $user]);

        return ['deleted' => $id, 'shifted' => $shifted] + $this->notifyChange('delete', $rule, $rule);
    }

    /**
     * Numbers the rule's sub-rules as every save does: in the order their sequences place them (their
     * fractions: 5.15 between 5.1 and 5.2; a tie keeps the list order), as the rule's sequence, a point
     * and their position, one place up to 9 sub-rules, two up to 99, three up to 999
     * (Rule::subSequence()). So no repeat, gap or place past the end is ever stored, and a rule that
     * moves takes its sub-rules with it (5.1 under rule 7 is 7.1). Left as they are when the rule's
     * sequence or any sub-rule's is not readable, for the validator to refuse.
     *
     * @param array<string, mixed> $rule
     * @return list<array{field: string, from: int|float, to: float, message: string}> each sub-rule renumbered
     */
    private static function numberSubRules(array &$rule): array
    {
        $parent = self::wholeNumber($rule['sequence'] ?? null);
        $subs = $rule['sub_rule'] ?? null;
        if ($parent === null || !is_array($subs) || !array_is_list($subs) || $subs === [] || count($subs) > Rule::MOST_SUB_RULES) {
            return [];
        }
        $places = [];
        foreach ($subs as $i => $sub) {
            $place = is_array($sub) ? Rule::subPlace($sub['sequence'] ?? null) : null;
            if ($place === null) {
                return [];
            }
            $places[$i] = $place;
        }
        $order = array_keys($places);
        usort($order, static fn(int $a, int $b): int => $places[$a] <=> $places[$b]);

        $moves = [];
        foreach ($order as $position => $i) {
            $to = Rule::subSequence($parent, $position + 1, count($subs));
            $from = (float) (is_string($subs[$i]['sequence']) ? $subs[$i]['sequence'] : Values::string($subs[$i]['sequence']));
            $rule['sub_rule'][$i]['sequence'] = $to;
            if (Rule::place($from) !== Rule::place($to)) {
                $moves[] = ['field' => "sub_rule.$i.sequence", 'from' => $from, 'to' => $to,
                    'message' => 'Sub-rule ' . Values::string($from) . ' is saved as ' . Values::string($to) . '.'];
            }
        }
        return $moves;
    }

    /**
     * The sub-rules renumbered under the sequence typed, named instead under the one the rule was saved
     * at: each `to` and its message, its place kept (Rule::underParent()).
     *
     * @param list<array{field: string, from: int|float, to: float, message: string}> $moves
     * @return list<array{field: string, from: int|float, to: float, message: string}>
     */
    private static function underSavedParent(array $moves, int $parent): array
    {
        return array_map(static function (array $move) use ($parent): array {
            $to = Rule::underParent($move['to'], $parent);
            return ['field' => $move['field'], 'from' => $move['from'], 'to' => $to,
                'message' => 'Sub-rule ' . Values::string($move['from']) . ' is saved as ' . Values::string($to) . '.'];
        }, $moves);
    }

    /** A whole number of 1 or more, as the validator reads one (an int, or digit text), or null. */
    /**
     * A rule id as every caller reads one, from the body (a number or its digits) or a path: a whole number of 1 or
     * more, its text at most 18 digits, so no cast can overflow it; null for anything else ("12abc", "007", 0, -5).
     */
    public static function id(mixed $id): ?int
    {
        return match (true) {
            is_int($id) => $id >= 1 ? $id : null,
            is_string($id) => preg_match('/^[1-9][0-9]{0,17}$/D', $id) === 1 ? (int) $id : null,
            default => null,
        };
    }

    private static function wholeNumber(mixed $v): ?int
    {
        $n = is_int($v) ? $v : (is_string($v) && preg_match(Rule::DIGITS, $v) === 1 ? (int) $v : null);
        return $n !== null && $n >= 1 ? $n : null;
    }

    /**
     * The sub-rules' sequences as renumbered, written into the rule to store, whose sub-rules may be the
     * object-keeping decode's.
     *
     * @param array<string, mixed> $toStore
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private static function withSubSequences(array $toStore, array $rule): array
    {
        if (!is_array($toStore['sub_rule'] ?? null) || !is_array($rule['sub_rule'] ?? null)) {
            return $toStore;
        }
        foreach ($toStore['sub_rule'] as $i => $sub) {
            if (!is_array($rule['sub_rule'][$i] ?? null) || !array_key_exists('sequence', $rule['sub_rule'][$i])) {
                continue;
            }
            if ($sub instanceof stdClass) {
                $sub->sequence = $rule['sub_rule'][$i]['sequence'];
            } elseif (is_array($sub)) {
                $toStore['sub_rule'][$i]['sequence'] = $rule['sub_rule'][$i]['sequence'];
            }
        }
        return $toStore;
    }

    /**
     * Why a save is kept out of the reserved sets, by field: the rule as saved already in one ("rule"), or
     * its type or area starting the prefix. [] when the save may go ahead.
     *
     * @param array<string, mixed> $rule
     * @param array<string, mixed>|null $previous the rule as stored, for an update
     * @return array<string, string>
     */
    private function closedTo(array $rule, ?array $previous): array
    {
        if (!$this->gated() || $this->reserved->editable) {
            return [];
        }
        $prefix = $this->reserved->prefix;
        if ($previous !== null && $this->reserved->holds($previous['type'] ?? null, $previous['area'] ?? null)) {
            return ['rule' => "Rule {$previous['id']} is in {$previous['type']} · {$previous['area']}, a reserved set (its type or area starts $prefix): it can be read here, not changed."];
        }
        $errors = [];
        if ($this->reserved->starts($rule['type'] ?? null)) {
            $errors['type'] = "A type that starts $prefix is reserved for Tapcraft's own Tap Rules: choose another.";
        }
        if ($this->reserved->starts($rule['area'] ?? null)) {
            $errors['area'] = "An area that starts $prefix is reserved for Tapcraft's own Tap Rules: choose another.";
        }
        return $errors;
    }

    /**
     * Runs the host's change hook. The change is already stored, so a failing hook must not turn it into a
     * failure: it is logged and reported as a warning.
     *
     * @param array<string, mixed> $rule
     * @param array<string, mixed>|null $previous
     * @return array{warning?: string}
     */
    private function notifyChange(string $event, array $rule, ?array $previous): array
    {
        if ($this->onChange === null) {
            return [];
        }
        try {
            ($this->onChange)($event, $rule, $previous);
            return [];
        } catch (Throwable $e) {
            $this->logger->warning('LogicTapcraft editor change hook failed', ['section' => $this->section, 'event' => $event, 'id' => $rule['id'] ?? null, 'exception' => $e]);
            return ['warning' => 'Saved, but the host could not finish its follow-up (for example clearing its cache).'];
        }
    }

    /**
     * The validated rule, with its JSON-valued fields (criteria given as a value, sub_rule, reaction)
     * taken from the object-keeping decode, so {} stays {} in what is stored. Without that decode (an
     * array body) the rule is stored as it is.
     *
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private static function keepObjects(array $rule, ?stdClass $asObjects): array
    {
        if ($asObjects === null) {
            return $rule;
        }
        foreach (['sub_rule', 'reaction', 'tags'] as $field) {
            if (($rule[$field] ?? null) || ($asObjects->$field ?? null) instanceof stdClass) {
                $rule[$field] = $asObjects->$field;
            }
        }
        if (is_array($rule['criteria'] ?? null)) {
            $rule['criteria'] = $asObjects->criteria;
        }
        return $rule;
    }

    /**
     * Trims the criteria text and the messages, turns empty optional fields into null and empty lists
     * into null. Type, area and active are left as sent: the validator refuses a type or area with
     * spaces at either end and an active that is not on or off, as a stored row is refused. An empty
     * object ({}) for sub_rule or reaction is not an empty list: it is kept (keepObjects()) for Rule to
     * refuse, never saved as nothing.
     *
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private static function normalize(array $rule, ?stdClass $asObjects): array
    {
        foreach (['criteria', 'pass', 'fail', 'warn', 'description'] as $field) {
            if (isset($rule[$field]) && is_string($rule[$field])) {
                $rule[$field] = trim($rule[$field]);
            }
        }
        foreach (['criteria', 'pass', 'warn', 'description'] as $field) {
            if (($rule[$field] ?? null) === '') {
                $rule[$field] = null;
            }
        }
        foreach (['sub_rule', 'reaction'] as $field) {
            if (($rule[$field] ?? null) === [] && !(($asObjects->$field ?? null) instanceof stdClass)) {
                $rule[$field] = null;
            }
        }
        if (isset($rule['id'])) {
            $rule['id'] = self::id($rule['id']);
        }
        if (isset($rule['sequence']) && is_string($rule['sequence']) && preg_match(Rule::DIGITS, $rule['sequence']) === 1) {
            $rule['sequence'] = (int) $rule['sequence'];
        }

        return $rule;
    }
}
