<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Editor;

use LogicTapcraft\Models\Rule;
use LogicTapcraft\Repositories\RuleRepository;
use LogicTapcraft\Repositories\RuleRepositoryInterface;
use LogicTapcraft\Services\Values;

/**
 * Validates a rule in editor form before it is saved.
 *
 * Errors are keyed by field path, so the editor can show each one beside its field:
 *   "area", "target", "sub_rule.0.fail", "reaction.1.ids", "sub_rule.2.reaction.0.scope" ...
 * The checks follow the stored schema (enums, column lengths) and the rule-authoring guidance
 * (dotted data paths, warn required on a reachable WARN branch, a script stored as base64 of ASCII,
 * a call's handler names). Each reaction is checked by its action. A rule and each sub-rule hold at
 * most MOST_REACTIONS reactions, and no data path has a part with a leading zero (items.01): both
 * engines read a list index only as 0 or a number with no leading zero, so the author learns of it
 * here, not when the rule never reads its item.
 */
final class RuleValidator
{
    // The enums are the Rule model's: an editor save is held to what the engine accepts.
    public const array ON_FAIL = Rule::ON_FAIL_ENUM;
    public const array ON_PASS = Rule::ON_PASS_ENUM;
    public const array REACTION_ACTIONS = Rule::REACTION_ACTION_ENUM;
    public const array REACTION_SCOPES = Rule::REACTION_SCOPE_ENUM;
    public const array REACTION_CONDITIONS = Rule::REACTION_CONDITION_ENUM;

    // The columns' sizes: a varchar counts characters (Unicode code points, characters()), description's too.
    private const int TYPE_MAX = 64;
    private const int AREA_MAX = 128;
    private const int TARGET_MAX = 1000;
    /**
     * The most criteria holds, in bytes as stored: a TEXT column's whole (an accent is two, an emoji four). A
     * sub-rule's criteria is held to the same, written as its JSON text, though its sub_rule column has no limit.
     */
    public const int CRITERIA_MAX = 65535;
    private const int MESSAGE_MAX = 255;
    public const int DESCRIPTION_MAX = 2000;
    /** The most reactions a rule, or a sub-rule, holds. */
    public const int MOST_REACTIONS = 50;

    public function __construct(private readonly RuleRepositoryInterface $repository)
    {
    }

    /**
     * @param array<string, mixed> $rule
     * @return array<string, string> field path => message; empty when the rule is valid
     */
    public function validate(array $rule): array
    {
        $errors = [];
        $operators = array_column($this->repository->operators(), 'name');

        // As a stored row reads it (Rule::asActive): "false", "yes" or a missing value is never read as on or off.
        if (!in_array($rule['active'] ?? null, [0, 1, true, false, '0', '1'], true)) {
            $errors['active'] = 'Active must be on or off: 1 or 0, true or false.';
        }
        // type, like area, is a grouping the host chooses to target Tap Rules with: free text.
        $type = $rule['type'] ?? null;
        if (!is_string($type) || trim($type) === '') {
            $errors['type'] = 'A type is required (a grouping the host targets with the area, such as STATUS or FORM_LOAD).';
        } elseif (self::characters($type) > self::TYPE_MAX) {
            $errors['type'] = 'The type is longer than ' . self::TYPE_MAX . ' characters.';
        } elseif (preg_match(Rule::EDGE_SPACE, $type) !== 0) {
            $errors['type'] = 'The type has a space at its start or end: remove it (a tap\'s rules are found by its exact type).';
        }

        $area = $rule['area'] ?? null;
        if (!is_string($area) || trim($area) === '') {
            $errors['area'] = 'An area is required (the status, action or screen the rule guards).';
            $area = '';
        } elseif (self::characters($area) > self::AREA_MAX) {
            $errors['area'] = 'The area is longer than ' . self::AREA_MAX . ' characters.';
        } elseif (preg_match(Rule::EDGE_SPACE, $area) !== 0) {
            $errors['area'] = 'The area has a space at its start or end: remove it (a tap\'s rules are found by its exact area).';
        }

        $sequence = $rule['sequence'] ?? null;
        $wholeNumber = is_int($sequence) || (is_string($sequence) && preg_match(Rule::DIGITS, $sequence) === 1);
        // Digit text past three digits is past the most, compared before any cast can overflow an int.
        if (!$wholeNumber || (int) $sequence < 1 || strlen(ltrim((string) $sequence, '0')) > 3 || (int) $sequence > Rule::MOST_RULES) {
            $errors['sequence'] = 'The sequence is a whole number from 1 to ' . Rule::MOST_RULES . ' (the evaluation order).';
        }
        // A sequence already used is not an error: the store places it (RuleSaver, through place()), after validating.

        $this->paths($rule['target'] ?? null, 'target', $errors, 'At least one target data path is required: ["source.field"].');
        // Counted as it is stored (RuleRepository writes the list with its text unescaped): é is one character.
        if (!isset($errors['target']) && self::characters((string) Values::json($rule['target'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > self::TARGET_MAX) {
            $errors['target'] = 'The targets are longer than the column allows (' . self::TARGET_MAX . ' characters).';
        }

        $this->operator($rule['operator_name'] ?? null, 'operator_name', $operators, $errors);
        $this->pathCount($rule['target'] ?? null, $rule['operator_name'] ?? null, false, 'target', $errors);
        $this->criteria($rule['criteria'] ?? null, $rule['operator_name'] ?? null, null, 'criteria', $errors);
        $this->outcome($rule, '', $errors);

        if (is_string($rule['description'] ?? null) && self::characters($rule['description']) > self::DESCRIPTION_MAX) {
            $errors['description'] = 'The description is longer than ' . number_format(self::DESCRIPTION_MAX) . ' characters (an accent or an emoji is one).';
        }

        $this->tags($rule, $errors);

        $subRules = $rule['sub_rule'] ?? null;
        if ($subRules !== null && $subRules !== []) {
            if (!is_array($subRules) || !array_is_list($subRules)) {
                $errors['sub_rule'] = 'Sub-rules must be a list.';
            } elseif (count($subRules) > Rule::MOST_SUB_RULES) {
                $errors['sub_rule'] = 'A rule has at most ' . Rule::MOST_SUB_RULES . ' sub-rules.';
            } else {
                foreach ($subRules as $i => $sub) {
                    $this->subRule($sub, "sub_rule.$i", $operators, $errors);
                }
            }
        }

        $this->reactions($rule['reaction'] ?? null, 'reaction', $errors);

        return $errors;
    }

    /** What the author is told of a tag Rule::tagsProblem() refuses, by its reason. */
    private const array TAG_ERRORS = [
        'a list of tags, [] for none' => 'Tags are a list of words or short phrases; leave them empty for none.',
        'at most ' . Rule::MOST_TAGS . ' tags' => 'A rule has at most ' . Rule::MOST_TAGS . ' tags.',
        'each tag is text' => 'A tag is text.',
        'each tag is 1 to ' . Rule::TAG_MAX . ' characters' => 'A tag is 1 to ' . Rule::TAG_MAX . ' characters.',
        'a tag has no space at either end' => 'This tag has a space at its start or end: remove it.',
        'a tag holds no line break or control character' => 'A tag holds no line break or control character.',
        'each tag once, compared without case' => 'This tag is already on the rule (tags compare without case: Closing is closing).',
    ];

    /**
     * The rule's tags, held to the engine's rule (Rule::tagsProblem()): left out, a rule has none. An error
     * on the list is keyed tags, one on a tag tags.<index>.
     *
     * @param array<string, mixed> $rule
     * @param array<string, string> $errors
     */
    private function tags(array $rule, array &$errors): void
    {
        if (!array_key_exists('tags', $rule)) {
            return;
        }
        $problem = Rule::tagsProblem($rule['tags']);
        if ($problem !== null) {
            [$at, $why] = $problem;
            $errors[$at === null ? 'tags' : "tags.$at"] = self::TAG_ERRORS[$why];
        }
    }

    /**
     * @param array<string, mixed> $sub
     * @param list<string> $operators
     * @param array<string, string> $errors
     */
    private function subRule(mixed $sub, string $at, array $operators, array &$errors): void
    {
        if (!is_array($sub)) {
            $errors[$at] = 'A sub-rule must be an object.';
            return;
        }
        // Each sub-rule is switched on or off, and ordered under its parent, on its own: read as a parent's are.
        if (!in_array($sub['active'] ?? null, [0, 1, true, false, '0', '1'], true)) {
            $errors["$at.active"] = 'Active must be on or off: 1 or 0, true or false.';
        }
        // Its place under its rule, in decimal: the save numbers it (5.1, 5.2, …), so only the form is checked.
        if (Rule::subPlace($sub['sequence'] ?? null) === null) {
            $errors["$at.sequence"] = 'Write its place as a decimal: its rule\'s sequence, a point, then 1 to 3 digits, not all 0 (5.1).';
        }
        $this->paths($sub['depends'] ?? null, "$at.depends", $errors, 'At least one depends data path is required: ["source.field"].');
        $this->operator($sub['operator_name'] ?? null, "$at.operator_name", $operators, $errors);
        $this->pathCount($sub['depends'] ?? null, $sub['operator_name'] ?? null, true, "$at.depends", $errors);
        $depends = is_array($sub['depends'] ?? null) ? count($sub['depends']) : null;
        if (!array_key_exists('criteria', $sub)) {
            $errors["$at.criteria"] = 'A sub-rule states its criteria: null when its operator takes none.';
        } else {
            $this->criteria($sub['criteria'] ?? null, $sub['operator_name'] ?? null, $depends ?? 1, "$at.criteria", $errors, true);
        }
        $this->outcome($sub, "$at.", $errors);
        $this->reactions($sub['reaction'] ?? null, "$at.reaction", $errors);
    }

    /**
     * on_fail / on_pass enums, pass, fail and warn as text, the pass and fail messages, and warn when a
     * WARN branch can be taken.
     *
     * @param array<string, mixed> $r
     * @param array<string, string> $errors
     */
    private function outcome(array $r, string $prefix, array &$errors): void
    {
        $onFail = $r['on_fail'] ?? null;
        $onPass = $r['on_pass'] ?? null;
        if (!in_array($onFail, self::ON_FAIL, true)) {
            $errors["{$prefix}on_fail"] = 'On fail is RESTRICT, WARN or LOG.';
        }
        if (!in_array($onPass, self::ON_PASS, true)) {
            $errors["{$prefix}on_pass"] = 'On pass is CONTINUE or WARN.';
        }
        // A message is text or nothing (as Rule reads it): 5, true or a list is never cast to text.
        $text = [];
        foreach (['pass', 'fail', 'warn'] as $field) {
            $value = $r[$field] ?? null;
            $text[$field] = is_string($value) ? $value : '';
            if ($value !== null && !is_string($value)) {
                $errors["$prefix$field"] = 'A message is text.';
            }
        }
        // Blank as Rule reads it: nothing but spaces, or the text "null" in any case.
        $blank = static fn(string $v): bool => trim($v) === '' || strtolower(trim($v)) === 'null';
        if (!isset($errors["{$prefix}pass"]) && $blank($text['pass'])) {
            $errors["{$prefix}pass"] = 'A pass message is required: it is what the user sees when the check passes.';
        }
        if (!isset($errors["{$prefix}fail"]) && $blank($text['fail'])) {
            $errors["{$prefix}fail"] = 'A fail message is required: it is what the user sees.';
        }
        if (!isset($errors["{$prefix}warn"]) && ($onFail === 'WARN' || $onPass === 'WARN') && $blank($text['warn'])) {
            $errors["{$prefix}warn"] = 'A warn message is required when a WARN outcome can happen.';
        }
        foreach ($text as $field => $value) {
            if (self::characters($value) > self::MESSAGE_MAX) {
                $errors["$prefix$field"] = 'Messages are at most ' . self::MESSAGE_MAX . ' characters.';
            }
        }
    }

    /** @param array<string, string> $errors */
    private function paths(mixed $paths, string $at, array &$errors, string $message): void
    {
        if (is_string($paths) && trim($paths) !== '') {
            $errors[$at] = 'Write the data paths as a list: ["source.field"], or ["a.b", "c.d"] for more than one.';
            return;
        }
        if (!is_array($paths) || !array_is_list($paths) || $paths === []) {
            $errors[$at] = $message;
            return;
        }
        foreach ($paths as $path) {
            if (!is_string($path) || !preg_match(Rule::REFERENCE, $path)) {
                $errors[$at] = 'Each data path is written "source.field": ["request.start"].';
                return;
            }
            $problem = self::leadingZero($path);
            if ($problem !== null) {
                $errors[$at] = $problem;
                return;
            }
        }
    }

    /**
     * Why a data path with a part such as 01 is refused, or null. Both engines read a list item only by
     * 0 or a number with no leading zero, so items.01 would never read one.
     */
    private static function leadingZero(string $path): ?string
    {
        foreach (explode('.', $path) as $part) {
            if (preg_match('/^0\d+$/D', $part) === 1) {
                $fixed = implode('.', array_map(static fn(string $p): string => preg_match('/^\d+$/D', $p) === 1 ? (string) (int) $p : $p, explode('.', $path)));
                return "A list index has no leading zero: $path never reads an item; write $fixed.";
            }
        }
        return null;
    }

    /**
     * @param list<string> $operators
     * @param array<string, string> $errors
     */
    private function operator(mixed $name, string $at, array $operators, array &$errors): void
    {
        if (!is_string($name) || !in_array($name, $operators, true)) {
            $errors[$at] = 'Choose an operator from the catalog.';
        }
    }

    /**
     * As many data paths as the operator reads, the Rule model's own count (Rule::valuesProblem): two
     * dates for date_tolerance, one or two depends for a numeric sub-rule, one otherwise.
     *
     * @param array<string, string> $errors
     */
    private function pathCount(mixed $paths, mixed $operator, bool $subRule, string $at, array &$errors): void
    {
        if (isset($errors[$at]) || !is_array($paths) || !is_string($operator) || !in_array($operator, Rule::OPERATOR_ENUM, true)) {
            return; // the paths' or the operator's own error says so
        }
        $problem = Rule::valuesProblem($operator, count($paths), $subRule);
        if ($problem !== null) {
            $errors[$at] = "The operator $problem.";
        }
    }

    /**
     * The operator's criteria grammar, the Rule model's own (Rule::criteriaProblem), so a save holds to
     * what both engines accept. A parent's criteria arrives as the text of its column ('[180]'); a
     * sub-rule's as its JSON value.
     *
     * @param array<string, string> $errors
     */
    /**
     * $text's length as a varchar column counts it: characters (Unicode code points), so an accent or an
     * emoji is one, never its bytes; text that is not UTF-8 is counted in bytes (refused elsewhere).
     */
    private static function characters(string $text): int
    {
        $count = preg_match_all('/./su', $text);
        return $count === false ? strlen($text) : $count;
    }

    private function criteria(mixed $criteria, mixed $operator, ?int $depends, string $at, array &$errors, bool $isValue = false): void
    {
        if (!is_string($operator) || !in_array($operator, Rule::OPERATOR_ENUM, true)) {
            return; // the operator's own error says so
        }
        // Measured as it is stored: a rule's criteria text as typed, any other value as the store writes its JSON (a whole
        // float 1.0, U+2028 escaped six bytes), so what passes the check fits the column.
        $stored = !$isValue && is_string($criteria) ? $criteria
            : (string) Values::json($criteria, RuleRepository::JSON);
        if (strlen($stored) > self::CRITERIA_MAX) {
            $errors[$at] = 'Criteria is longer than ' . number_format(self::CRITERIA_MAX) . ' bytes as stored (an accent is two, an emoji four).';
            return;
        }
        if (!$isValue && is_string($criteria)) {
            $text = trim($criteria);
            if ($text === '' || $text === 'null') {
                $criteria = null;
            } else {
                $criteria = json_decode($text, false);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    $errors[$at] = 'Criteria is JSON, for example [180], ["{{ lender.max_amount }}"] or ["LEASED", "FINANCED"]: this is not valid JSON.';
                    return;
                }
            }
        } elseif (is_array($criteria)) {
            // A decoded request body: lists stay lists, objects become objects again for the grammar.
            // Through Values::json(), so no number loses a digit to the host's serialize_precision.
            $criteria = json_decode((string) Values::json($criteria, 0), false);
        }
        $problem = Rule::criteriaProblem($operator, $criteria, $depends);
        if ($problem !== null) {
            $errors[$at] = "Criteria: $problem.";
            return;
        }
        $entries = is_array($criteria) ? $criteria : (is_object($criteria) ? get_object_vars($criteria) : []);
        foreach ($entries as $entry) {
            $path = Values::reference($entry);
            $problem = $path === null ? null : self::leadingZero($path);
            if ($problem !== null) {
                $errors[$at] = "Criteria: $problem";
                return;
            }
        }
    }

    /** @param array<string, string> $errors */
    private function reactions(mixed $reactions, string $at, array &$errors): void
    {
        if ($reactions === null || $reactions === []) {
            return;
        }
        if (!is_array($reactions) || !array_is_list($reactions)) {
            $errors[$at] = 'Reactions must be a list.';
            return;
        }
        if (count($reactions) > self::MOST_REACTIONS) {
            $errors[$at] = 'A rule, and each sub-rule, has at most ' . self::MOST_REACTIONS . ' reactions.';
            return;
        }
        foreach ($reactions as $i => $r) {
            $p = "$at.$i";
            if (!is_array($r)) {
                $errors[$p] = 'A reaction must be an object.';
                continue;
            }
            $action = $r['action'] ?? null;
            if (!in_array($action, self::REACTION_ACTIONS, true)) {
                $errors["$p.action"] = 'The action is readonly, hide, remove, script or call.';
                continue;
            }
            $element = in_array($action, Rule::ELEMENT_ACTION_ENUM, true);
            if ($element && !in_array($r['scope'] ?? null, self::REACTION_SCOPES, true)) {
                $errors["$p.scope"] = 'The scope is self, parent or closest_li.';
            } elseif (!$element && array_key_exists('scope', $r)) {
                $errors["$p.scope"] = "A $action reaction takes no scope.";
            }
            if (!in_array($r['on_condition'] ?? null, self::REACTION_CONDITIONS, true)) {
                $errors["$p.on_condition"] = 'Choose when it runs: on_pass or on_fail.';
            }
            $ids = $r['ids'] ?? null;
            if (!is_array($ids) || !array_is_list($ids) || $ids === [] || array_filter($ids, static fn($id) => !is_string($id) || trim($id) === '') !== []) {
                $errors["$p.ids"] = match ($action) {
                    'script' => 'The script is required.',
                    'call' => 'At least one handler name is required.',
                    default => 'At least one element id is required.',
                };
            } elseif ($action === 'script') {
                $script = count($ids) === 1 ? base64_decode($ids[0], true) : false;
                if ($script === false || preg_match(Rule::ASCII_ONLY, $script) !== 1) {
                    $errors["$p.ids"] = 'The script must be stored as one base64 text of ASCII-only JavaScript.';
                }
            } elseif ($action === 'call') {
                $bad = array_values(array_filter($ids, static fn(string $id) => preg_match(Rule::HANDLER_NAME, $id) !== 1));
                if ($bad !== []) {
                    $errors["$p.ids"] = "Not a handler name: {$bad[0]}. A name is a letter or _, then letters, digits, _ and dots.";
                } elseif (count(array_unique($ids)) !== count($ids)) {
                    $errors["$p.ids"] = 'A handler is named twice.';
                }
            }
        }
    }
}
