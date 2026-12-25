<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Services;

use LogicTapcraft\Exceptions\LogicTapcraftEngineError;
use LogicTapcraft\Exceptions\BlankFieldException;
use LogicTapcraft\Exceptions\MissingFieldException;
use LogicTapcraft\Exceptions\LogicTapcraftException;
use LogicTapcraft\Exceptions\UnreadableBoundException;
use LogicTapcraft\Hits\Run;
use LogicTapcraft\Logging\DebugGate;
use LogicTapcraft\Models\Rule;
use Psr\Log\LoggerInterface;
use stdClass;
use Throwable;

/**
 * Evaluates one tap's rules and returns the result. Mirrors the JS engine's engine/evaluate.js and
 * engine/conclusion.js: the same flow, the same conclusion, the same result shape
 * (see docs/reference/results-and-failure-semantics.md).
 *
 * - Inactive rules never run. The rest are evaluated in sequence order: the parents by their
 *   sequence, and each parent's sub-rules by theirs, whatever order they came in. An inactive
 *   sub-rule is presented, never evaluated: a pass by default, marked inactive, triggering nothing.
 * - Only a failed RESTRICT blocks, a parent before its own sub-rules, in that order. WARN and LOG
 *   never block.
 * - Sub-rules run only when their parent passes, each with its own on_fail.
 * - A rule (or sub-rule) that can't be evaluated takes itself out of the set and nothing else with
 *   it; the reason is reported in engine_error, beside the verdict the rest of the set reaches. That
 *   covers a row Rule refuses, a {{ }} reference that resolves to nothing (null, "" or blank text),
 *   and a rule that reads a source that could not be had (not loaded, or not JSON): a source that is
 *   down takes out only the rules that read it, never the run.
 * - runEvaluation() never throws to the caller.
 *
 * - The reactions each usable rule's outcome triggered are listed in the result, in order (a parent's,
 *   then its sub-rules'). A reaction reacts to the verdict, which is settled first and never changes.
 *   A triggered call is handed to the host's handlers by name (fire and forget), and carries one
 *   receipt per name in `handled`: 200 reached, 501 no handler, 500 the handler threw. The engine
 *   itself never includes, requires or evals anything; what a handler does (include a file it chose,
 *   switch a path, set a flag) is the host's.
 *
 * The data the rules read is loaded first, through DataSourceService::load(); rules depend on data
 * sources, never the reverse. Every source must be JSON: one that is not is unavailable to the rules that read it.
 *
 * engine_error, when anything went wrong, is {message, dropped}: a one-line message, and one entry per
 * rule or sub-rule taken out of the set: {rule: {id, sequence}, reason, message, context}, a sub-rule
 * named by its own sequence (5.1).
 *
 * Timed ($timed), it keeps each parent rule's time with its sub-rules for its caller to record (ruleElapsedUs(),
 * for a Hits\Run): the engine records nothing itself, and the times are never part of the result. Untimed, the
 * default, no clock is read.
 */
final class LogicTapcraftService
{
    /**
     * The operator for which a field that is not in the data, or holds nothing, is an answer: exists
     * asks exactly that. Every other operator but is_empty (below) needs a value to judge, so a rule
     * whose field is missing or blank drops out, naming it. Mirrors ANSWERS_NOTHING in the JS engine's engine/evaluate.js.
     */
    public const array ANSWERS_NOTHING = ['exists'];

    /**
     * The operator for which a field that is there and holds nothing, or an object, is an answer:
     * is_empty asks whether it holds anything. A field that is not in the data is unknown, never empty,
     * so it drops the rule as for every other operator. Mirrors ANSWERS_EMPTY in engine/evaluate.js.
     */
    public const array ANSWERS_EMPTY = ['is_empty'];

    /**
     * The operators that seek a value in a set. A field that is there and holds nothing is judged:
     * whether nothing is a member is their question. Mirrors SET_OPERATORS in engine/evaluate.js.
     */
    public const array SET_OPERATORS = ['in_set', 'not_in_set'];

    /** The operators that read booleans. Mirrors BOOLEAN_OPERATORS in engine/evaluate.js. */
    public const array BOOLEAN_OPERATORS = ['is_true', 'is_false'];

    /** The operators that read dates. Mirrors DATE_OPERATORS in the JS engine's engine/evaluate.js. */
    public const array DATE_OPERATORS = ['date_tolerance', 'days_from_today_>=', 'days_from_today_<=', 'day_of_month_<='];

    /** The operators that read numbers from the data. Mirrors NUMBER_OPERATORS in the JS engine's engine/evaluate.js. */
    public const array NUMBER_OPERATORS = ['num_>', 'num_>=', 'num_<', 'num_<=', 'num_=', 'num_!=', 'between', 'outside'];

    /** The operators that compare values as text. Mirrors TEXT_OPERATORS in the JS engine's engine/evaluate.js. */
    public const array TEXT_OPERATORS = ['str_=', 'str_!=', 'in_set', 'not_in_set', 'regex'];

    /** @var array<string, mixed> */
    private array $dataSources;

    /** The host's logger behind the gate (DebugGate::gate()). */
    private LoggerInterface $logger;

    /** The config's debug, as the logger says it (DebugGate::on()): whether engine_error may carry a foreign exception's text. */
    private bool $debug;

    /** @var array<int, int> each parent rule's sequence => its time with its sub-rules, in whole microseconds (kept only when timed) */
    private array $ruleElapsedUs = [];

    /**
     * @param list<Rule|array<string, mixed>> $tapRules the rules for one (type, area), as Rule objects or
     *        stored rows, in the order to evaluate them. An inactive one is skipped, never evaluated
     *        (inactive()); each other row is read through Rule::fromArray() as it is reached, and a row
     *        it refuses drops out of the set alone, named in engine_error
     * @param array<string, mixed> $dataSources source name => data (objects or arrays)
     * @param array<string, callable(array<string, mixed>, array<string, mixed>): void> $reactionHandlers
     *        handler name => fn(reaction, dataSources), called for each name a triggered call reaction
     *        lists: the host's own, none built in; a name with no handler is answered 501
     * @param array<string, array{reason: string, detail?: ?string, criteria?: ?array<string, mixed>}> $unavailable
     *        source name => why it could not be loaded (a DataSourceException reason, what it said, the
     *        criteria it was loaded with): every rule or sub-rule that reads it drops out, the rest run
     * @param array{type?: string, area?: string} $where the set's type and area, when the caller knows
     *        them: named on the lines that speak of the whole set (EMPTY, UNCHECKED), as the JS engine's are
     * @param list<string> $loaded the sources in $dataSources that DataSourceService::load() answered, as it
     *        answered them: held to JSON there, so not walked again here. Name only those: data handed in
     *        any other way is checked
     * @param bool $timed whether each parent rule is timed, for the caller to record (ruleElapsedUs())
     */
    public function __construct(
        private EvaluationMethod $evalMethods,
        LoggerInterface $logger,
        private array $tapRules,
        array $dataSources,
        private array $reactionHandlers = [],
        private array $unavailable = [],
        private array $where = [],
        private array $loaded = [],
        private bool $timed = false,
    ) {
        // Checked and handed to the operators in runEvaluation(), inside its try: data that is not
        // JSON is an engine_error, never a throw from here.
        $this->dataSources = $dataSources;
        $this->logger = DebugGate::gate($logger);
        $this->debug = DebugGate::on($this->logger);
    }

    /**
     * The single result the engine returns when it could not evaluate at all. success stays true (a
     * broken rail doesn't close the road) and engine_error says the rails were down.
     *
     * @return array<string, mixed>
     */
    public static function engineUnevaluated(string $reason): array
    {
        return [
            'success' => true,
            'engine_error' => ['message' => $reason, 'dropped' => []],
            'conclusion_by' => 'engine',
            'conclusion_notice' => null,
            'evaluations' => [],
            'warnings' => [],
            'failed_without_blocking' => ['warned' => 0, 'logged' => 0],
            'reactions' => [],
        ];
    }

    /**
     * The engine's entry point. Always returns one result shape, never throws.
     *
     * @return array<string, mixed>
     */
    public function runEvaluation(): array
    {
        $this->ruleElapsedUs = [];
        try {
            $this->useData();
            $result = $this->evaluateTapRules();
        } catch (Throwable $e) {
            $message = self::failureDetail($e, 'the Tap Rules could not be evaluated', $this->debug);
            $this->logger->error('LogicTapcraft could not evaluate: proceeding UNCHECKED.', $this->where + ['message' => $message, 'exception' => $e]);
            $result = self::engineUnevaluated($message);
        }
        return $result;
    }

    /**
     * Each parent rule's time with its sub-rules in the last runEvaluation(), timed: sequence => whole microseconds
     * (a rule whose sequence could not be read is not timed). Empty when untimed.
     *
     * @return array<int, int>
     */
    public function ruleElapsedUs(): array
    {
        return $this->ruleElapsedUs;
    }

    /**
     * Each data source must be JSON (JsonData), as DataSourceService::load() holds what it fetches;
     * data handed in directly is held to the same (a source load() answered, named in $loaded, was held
     * there and is not walked twice). A source that is not is unavailable: it is left out of the data,
     * and the rules that read it drop out, naming the first value JSON cannot carry.
     */
    private function useData(): void
    {
        $loaded = array_flip($this->loaded);
        foreach ($this->dataSources as $name => $data) {
            if (isset($loaded[(string) $name])) {
                continue;
            }
            $problem = JsonData::problem($data, (string) $name);
            if ($problem !== null) {
                $this->logger->error('A data source is not JSON: the rules that read it drop out; the rest of the set still applies.', [
                    'source' => (string) $name, 'problem' => $problem,
                ]);
                $this->unavailable[(string) $name] = ['reason' => 'invalid_data_format', 'detail' => $problem]
                    + ($this->unavailable[(string) $name] ?? []);
                unset($this->dataSources[$name]);
            }
        }
        $this->evalMethods->setDataSource($this->dataSources);
    }

    /**
     * Throws when the paths a rule (or sub-rule) reads reach a source that could not be had, so it drops
     * out of the set naming the source, why, the criteria it was loaded with and the paths it reads.
     *
     * @param list<mixed> $fields the target or depends
     * @throws LogicTapcraftEngineError
     */
    private function refuseUnavailable(array $fields, mixed $criteria): void
    {
        if ($this->unavailable === []) {
            return;
        }
        $entries = is_object($criteria) ? get_object_vars($criteria) : (is_array($criteria) ? $criteria : [$criteria]);
        $paths = array_values(array_filter($fields, 'is_string'));
        foreach ($entries as $entry) {
            $reference = Values::reference($entry);
            if ($reference !== null) {
                $paths[] = $reference;
            }
        }
        $bySource = [];
        foreach (array_unique($paths) as $path) {
            $bySource[explode('.', $path, 2)[0]][] = $path;
        }
        foreach ($bySource as $source => $read) {
            $why = $this->unavailable[$source] ?? null;
            if ($why !== null) {
                throw new LogicTapcraftEngineError(self::unavailableMessage((string) $source, $why, $read), 'source_unavailable', [
                    'source' => (string) $source, 'source_reason' => $why['reason'], 'detail' => $why['detail'] ?? null,
                    'criteria' => Rule::jsOrdered($why['criteria'] ?? null), 'reads' => $read,
                ]);
            }
        }
    }

    /**
     * 'data source "policy" is unavailable (no_record; loaded with {"foreign_key":"x"}); it reads
     * "policy.max_days"', as the JS engine's unavailableMessage() writes it.
     *
     * @param array{reason: string, detail?: ?string, criteria?: ?array<string, mixed>} $why
     * @param list<string> $paths
     */
    private static function unavailableMessage(string $source, array $why, array $paths): string
    {
        $because = $why['reason'] . (($why['detail'] ?? null) !== null ? ": {$why['detail']}" : '');
        if (($why['criteria'] ?? null) !== null) {
            // Rule::jsonText(), as JS writes it: 5.0 is 5, U+2028 as it is, the keys in JavaScript's order.
            $because .= '; loaded with ' . Rule::jsonText($why['criteria']);
        }
        return sprintf('data source "%s" is unavailable (%s); it reads %s', $source, $because,
            implode(', ', array_map(static fn(string $p): string => "\"$p\"", $paths)));
    }

    /** Keeps a parent rule's time, from $started (hrtime) to now, when it is timed ($sequence not null). */
    private function timed(?int $sequence, int $started): void
    {
        if ($sequence !== null && $sequence >= 1) {
            $this->ruleElapsedUs[$sequence] = min(Run::MOST_US, max(0, intdiv(hrtime(true) - $started, 1000)));
        }
    }

    /** @return array<string, mixed> */
    private function evaluateTapRules(): array
    {
        $results = [];
        $engineErrors = [];
        $skipped = 0;
        $skip = function (mixed $row) use (&$skipped): void {
            $skipped++;
            $this->logger->debug('Rule is inactive and was skipped: an inactive rule never runs.', ['rule' => self::rowRef($row)]);
        };

        // Evaluated in sequence order, whatever order the set came in: each row by the sequence it states,
        // before anything else in it is read, so its log lines and engine_error entries come in that
        // order too. A row whose sequence can't be read goes last. The store keeps a sequence unique in
        // its (type, area); rows that share one keep the order given: each row's sequence is read once, then
        // sorted by asort, which is stable and keeps each row's key.
        $sequences = array_map(static fn(mixed $row): int => self::rowRef($row)['sequence'] ?? Rule::MOST_RULES + 1, $this->tapRules);
        asort($sequences);
        $ordered = array_map(fn(int|string $i): mixed => $this->tapRules[$i], array_keys($sequences));

        foreach ($ordered as $row) {
            if (self::inactive($row)) {
                $skip($row);
                continue;
            }
            // Each parent timed with its sub-rules, only when the caller asked: a rule whose sequence can't be read
            // names no hit, and is not timed.
            $timed = $this->timed ? self::rowRef($row)['sequence'] : null;
            $ruleStarted = $timed !== null ? hrtime(true) : 0;
            try {
                $rule = self::read($row);
            } catch (Throwable $e) {
                $detail = self::failureDetail($e, 'the rule could not be read', $this->debug);
                // One ERROR line per rule dropped (its names; the whole entry at DEBUG).
                $entry = self::dropped(self::rowRef($row), 'row_refused', $detail, ['column' => self::refusedColumn($detail)]);
                $engineErrors[] = $entry;
                $this->logDropped('Rule could not be read and was SKIPPED; the rest of the set still applies.', $entry);
                $this->timed($timed, $ruleStarted);
                continue;
            }
            try {
                $evaluation = $this->evaluateRule($rule, $engineErrors);
                $results[] = [
                    'id' => $rule->id,
                    'type' => $rule->type,
                    'area' => $rule->area,
                    'sequence' => $rule->sequence,
                    'passed' => $evaluation['passed'],
                    'on_fail' => $rule->onFail,
                    'on_pass' => $rule->onPass,
                    'target' => $rule->target,
                    'operator' => $rule->operatorName,
                    'criteria' => $rule->criteria,
                    'pass' => $rule->pass,
                    'fail' => $rule->fail,
                    'warn' => $rule->warn,
                    'sub_rule' => $evaluation['sub_rule'],
                    'reaction' => $rule->reaction,
                ];
            } catch (Throwable $e) {
                $detail = self::failureDetail($e, 'the rule could not be evaluated', $this->debug);
                [$reason, $context] = self::classify($e);
                $entry = self::dropped(['id' => $rule->id, 'sequence' => $rule->sequence], $reason, $detail, $context);
                $engineErrors[] = $entry;
                $this->logDropped('Rule could not be evaluated and was SKIPPED; the rest of the set still applies.', $entry);
            }
            $this->timed($timed, $ruleStarted);
        }
        $this->evalMethods->scope(null);
        if ($skipped === count($this->tapRules)) {
            $this->logger->error('LogicTapcraft Tap Rules are EMPTY: nothing was enforced. The area has no rules, or all are inactive.', $this->where);
        }

        $summary = $this->finalEvaluationSummary($results, $engineErrors);
        $summary['reactions'] = $this->dispatchReactions($summary['reactions']);
        return $summary;
    }

    /**
     * Hands each triggered call reaction to the host handlers its ids name, in order, and adds its
     * receipts: `handled`, one per name, {name, status, ok, message}. 200 the handler took it ("<name>
     * Handler Reached"), 501 no handler has that name ("Not Implemented"), 500 the handler threw
     * ("Handler Failed"; the reason is logged, never put in the result). A receipt says whether the
     * hand-off happened, never what the handler went on to do, and none of them changes the verdict.
     * readonly, hide, remove and script act on a page, so the PHP engine lists them and runs none.
     *
     * @param list<array<string, mixed>> $reactions
     * @return list<array<string, mixed>> the same reactions, each call with its receipts
     */
    private function dispatchReactions(array $reactions): array
    {
        foreach ($reactions as $i => $reaction) {
            if ($reaction['action'] !== 'call') {
                continue;
            }
            $handled = [];
            foreach ($reaction['ids'] as $name) {
                $handler = $this->reactionHandlers[$name] ?? null;
                if ($handler === null) {
                    $this->logger->warning('No handler is registered for a triggered call reaction; it did nothing.', $this->where + [
                        'handler' => $name, 'sequence' => $reaction['sequence'],
                    ]);
                    $handled[] = ['name' => $name, 'status' => 501, 'ok' => false, 'message' => 'Not Implemented'];
                    continue;
                }
                try {
                    $handler($reaction, $this->dataSources);
                    $handled[] = ['name' => $name, 'status' => 200, 'ok' => true, 'message' => "$name Handler Reached"];
                } catch (Throwable $e) {
                    $this->logger->error('A call reaction handler failed; the verdict stands.', $this->where + [
                        'handler' => $name, 'sequence' => $reaction['sequence'], 'exception' => $e,
                    ]);
                    $handled[] = ['name' => $name, 'status' => 500, 'ok' => false, 'message' => 'Handler Failed'];
                }
            }
            $reactions[$i]['handled'] = $handled;
        }
        return $reactions;
    }

    /**
     * Every operator but exists (and is_empty and the sets, once their field is in the data) confirms it has a value to
     * judge before it runs: a rule's target or a
     * sub-rule's depends that names a field not in the data throws MissingFieldException, and one whose
     * field holds nothing (Values::blank) throws BlankFieldException, so the rule drops out naming the
     * field, nothing under it running. Never a verdict on nothing.
     *
     * @param list<string> $fields
     * @throws MissingFieldException|BlankFieldException
     */
    private function refuseNothingToJudge(string $operator, array $fields): void
    {
        if (in_array($operator, self::ANSWERS_NOTHING, true)) {
            return;
        }
        $absent = $this->evalMethods->missingPaths($fields);
        if ($absent !== []) {
            throw new MissingFieldException($absent);
        }
        if (in_array($operator, self::ANSWERS_EMPTY, true)) {
            return;
        }
        // Each field's value read once, for every check below: the data does not change while a set runs.
        $values = array_map(fn(mixed $f): array => $this->evalMethods->getPropertyByPath([$f]), $fields);
        $blank = array_values(array_filter($fields,
            static fn(mixed $f, int|string $i): bool => is_string($f) && Values::blank($values[$i]), ARRAY_FILTER_USE_BOTH));
        if ($blank !== [] && !in_array($operator, self::SET_OPERATORS, true)) {
            throw new BlankFieldException($blank);
        }
        $this->refuseObject($fields, $values);
        $this->refuseSeveral($fields, $values);
        $this->refuseNotABoolean($operator, $fields, $values);
        $this->refuseNotANumber($operator, $fields, $values);
        $this->refuseNumberOutOfTextRange($operator, $fields, $values);
        $this->refuseNotADate($operator, $fields, $values);
    }

    /**
     * An operator judges a value, never an object: a field holding an object (a stdClass, as JSON decodes
     * it), or a list with one in it, drops the rule out naming it (field_not_a_value), never read as
     * "[object Object]".
     *
     * @param list<string> $fields
     * @param array<int|string, list<mixed>> $values each field's value, read once by refuseNothingToJudge()
     * @throws LogicTapcraftEngineError
     */
    private function refuseObject(array $fields, array $values): void
    {
        $objects = array_values(array_filter($fields, static function (mixed $f, int|string $i) use ($values): bool {
            foreach (Values::flatList($values[$i]) as $v) {
                if ($v instanceof stdClass) {
                    return true;
                }
            }
            return false;
        }, ARRAY_FILTER_USE_BOTH));
        if ($objects !== []) {
            throw LogicTapcraftEngineError::notAValue($objects);
        }
    }

    /**
     * An operator reads one value from each field: a field holding several (a list of more than one, once
     * a list of one is read as its value) drops the rule out naming it (field_several_values), never
     * judged on its first.
     *
     * @param list<string> $fields
     * @param array<int|string, list<mixed>> $values each field's value, read once by refuseNothingToJudge()
     * @throws LogicTapcraftEngineError
     */
    private function refuseSeveral(array $fields, array $values): void
    {
        $several = array_values(array_filter($fields,
            static fn(mixed $f, int|string $i): bool => Values::severalValues($values[$i][0] ?? null), ARRAY_FILTER_USE_BOTH));
        if ($several !== []) {
            throw LogicTapcraftEngineError::severalValues($several);
        }
    }

    /**
     * is_true and is_false judge only booleans (Values::isBooleanValue): a field holding anything else
     * ("yes", 7, "TRUE") drops the rule out naming it (field_not_a_boolean), never failed as if it were judged.
     *
     * @param list<string> $fields
     * @param array<int|string, list<mixed>> $values each field's value, read once by refuseNothingToJudge()
     * @throws LogicTapcraftEngineError
     */
    private function refuseNotABoolean(string $operator, array $fields, array $values): void
    {
        if (!in_array($operator, self::BOOLEAN_OPERATORS, true)) {
            return;
        }
        $notBooleans = array_values(array_filter($fields,
            static fn(mixed $f, int|string $i): bool => !Values::isBooleanValue(Values::oneValue($values[$i][0] ?? null)), ARRAY_FILTER_USE_BOTH));
        if ($notBooleans !== []) {
            throw LogicTapcraftEngineError::notABoolean($notBooleans);
        }
    }

    /**
     * A number operator judges only numbers (Values::number): a field holding anything else (text that
     * is not number text, a boolean) drops the rule out naming it
     * (field_not_a_number), never failed as if it were a number.
     *
     * @param list<string> $fields
     * @param array<int|string, list<mixed>> $values each field's value, read once by refuseNothingToJudge()
     * @throws LogicTapcraftEngineError
     */
    private function refuseNotANumber(string $operator, array $fields, array $values): void
    {
        if (!in_array($operator, self::NUMBER_OPERATORS, true)) {
            return;
        }
        $notNumbers = array_values(array_filter($fields,
            static fn(mixed $f, int|string $i): bool => is_nan(Values::number($values[$i][0] ?? null)), ARRAY_FILTER_USE_BOTH));
        if ($notNumbers !== []) {
            throw LogicTapcraftEngineError::notANumber($notNumbers);
        }
    }

    /**
     * A text operator writes a number as text only inside Values::isTextSafeNumber(): a field holding a
     * number past 9007199254740991, or nearer 0 than 0.000001 (or a list with one), drops the rule out
     * naming it (field_number_out_of_range), never compared as 1e+21 or a rounded whole number.
     *
     * @param list<string> $fields
     * @param array<int|string, list<mixed>> $values each field's value, read once by refuseNothingToJudge()
     * @throws LogicTapcraftEngineError
     */
    private function refuseNumberOutOfTextRange(string $operator, array $fields, array $values): void
    {
        if (!in_array($operator, self::TEXT_OPERATORS, true)) {
            return;
        }
        $outside = array_values(array_filter($fields,
            static fn(mixed $f, int|string $i): bool => Values::holdsNumberOutOfTextRange($values[$i]), ARRAY_FILTER_USE_BOTH));
        if ($outside !== []) {
            throw LogicTapcraftEngineError::numberOutOfRange($outside);
        }
    }

    /**
     * A date operator judges only dates (Values::dateEpoch): a field holding anything else drops the
     * rule out naming it (field_not_a_date), never read as some other date or failed as if it were one.
     *
     * @param list<string> $fields
     * @param array<int|string, list<mixed>> $values each field's value, read once by refuseNothingToJudge()
     * @throws LogicTapcraftEngineError
     */
    private function refuseNotADate(string $operator, array $fields, array $values): void
    {
        if (!in_array($operator, self::DATE_OPERATORS, true)) {
            return;
        }
        $notDates = array_values(array_filter($fields, static function (mixed $f, int|string $i) use ($values): bool {
            foreach (Values::flatList($values[$i]) as $v) {
                if (Values::dateEpoch($v) === null) {
                    return true;
                }
            }
            return false;
        }, ARRAY_FILTER_USE_BOTH));
        if ($notDates !== []) {
            throw LogicTapcraftEngineError::notADate($notDates);
        }
    }

    /**
     * A DEBUG line's message: the text its outcome shows, the warning when the WARN branch is taken ($branch is the
     * on_pass or on_fail it took), else its pass or fail text; only when that text isn't blank. The same as the JS
     * port's (engine/evaluate.js).
     *
     * @return array{message?: string}
     */
    private static function outcomeMessage(mixed $branch, bool $passed, mixed $pass, mixed $fail, mixed $warn): array
    {
        $text = $branch === 'WARN' ? $warn : ($passed ? $pass : $fail);
        return is_string($text) && $text !== '' ? ['message' => $text] : [];
    }

    /**
     * A DEBUG line's words for a check, and the value behind each {{ }} reference in its criteria: checked, and references
     * only when the criteria hold one. The same words as the JS port's (engine/evaluate.js), and the Practice Lane's Run it.
     *
     * @param list<mixed> $fields
     * @return array{checked: string, references?: array<string, mixed>}
     */
    private function checkedAndReferences(array $fields, string $operator, mixed $criteria): array
    {
        $checked = implode(', ', array_map(strval(...), $fields)) . " $operator"
            . ($criteria === null ? '' : ' ' . Rule::jsonText($criteria));
        $read = array_values(array_filter(array_map(Values::reference(...), is_array($criteria) ? $criteria : []), static fn(?string $r): bool => $r !== null));
        if ($read === []) {
            return ['checked' => $checked];
        }
        $references = [];
        foreach ($read as $path) {
            $references[$path] = $this->evalMethods->getPropertyByPath($path)[0] ?? null;
        }
        return ['checked' => $checked, 'references' => $references];
    }

    /**
     * One rule, then (when it passed) its sub-rules.
     *
     * @param list<array<string, mixed>> $engineErrors collects an entry for any sub-rule that couldn't be evaluated
     * @return array{passed: bool, sub_rule: list<array<string, mixed>>}
     */
    private function evaluateRule(Rule $rule, array &$engineErrors): array
    {
        $targetValue = $this->flattenOnce(array_map(Values::oneValue(...), $this->evalMethods->getPropertyByPath($rule->target)));
        if (count($targetValue) === 1) {
            $targetValue = $targetValue[0];
        }
        if (!$this->evalMethods->supports($rule->operatorName)) {
            throw new LogicTapcraftEngineError("Unsupported operator: {$rule->operatorName}", 'unsupported_operator', ['operator' => $rule->operatorName]);
        }
        $this->refuseUnavailable($rule->target, $rule->criteria);

        // A target field not in the data (MissingFieldException) or holding nothing (BlankFieldException),
        // and a reference in the criteria that resolves to nothing (UnreadableBoundException), drop the
        // rule out, its sub-rules never running.
        $this->refuseNothingToJudge($rule->operatorName, $rule->target);
        $this->evalMethods->scope(['id' => $rule->id, 'sequence' => $rule->sequence]);
        $passed = $this->evalMethods->run($rule->operatorName, $targetValue, $rule->criteria);
        // The one DEBUG line per rule: what it read and what it decided (engine/evaluate.js's too). Built with debug on alone.
        if ($this->debug) {
            $this->logger->debug('Rule evaluated:', ['rule' => ['id' => $rule->id, 'sequence' => $rule->sequence], 'operator' => $rule->operatorName,
                'target' => $rule->target, 'read' => $targetValue, 'criteria' => $rule->criteria, 'passed' => $passed]
                + $this->checkedAndReferences($rule->target, $rule->operatorName, $rule->criteria)
                + self::outcomeMessage($passed ? $rule->onPass : $rule->onFail, $passed, $rule->pass, $rule->fail, $rule->warn));
        }

        $subResults = [];
        if ($passed && $rule->subRule) {
            // Each sub-rule stands alone, in its own sequence order (5.1, 5.2; stable: a shared sequence
            // keeps the stored order), named by that sequence everywhere. An inactive one is presented,
            // never evaluated: nothing it reads is read, and it passes by default, marked inactive,
            // triggering no reaction and no warning.
            $ordered = $rule->subRule;
            usort($ordered, static fn(stdClass $a, stdClass $b): int => Rule::place($a->sequence) <=> Rule::place($b->sequence));

            // The same isolation one level down: a sub-rule that can't be evaluated removes itself; its
            // siblings still apply.
            foreach ($ordered as $sub) {
                if (!$sub->active) {
                    $this->logger->debug('sub_rule is inactive: presented as a pass, never evaluated.',
                        ['rule' => ['id' => $rule->id, 'sequence' => $sub->sequence]]);
                    $subResults[] = array_replace(get_object_vars($sub), ['passed' => true, 'inactive' => true]);
                    continue;
                }
                try {
                    $this->evalMethods->scope(['id' => $rule->id, 'sequence' => $sub->sequence]);
                    $subResults[] = array_replace($this->evaluateSubRule($sub, $rule->id), ['inactive' => false]);
                } catch (Throwable $e) {
                    $detail = self::failureDetail($e, 'the sub_rule could not be evaluated', $this->debug);
                    [$reason, $context] = self::classify($e);
                    $entry = self::dropped(['id' => $rule->id, 'sequence' => $sub->sequence], $reason, $detail, $context);
                    $engineErrors[] = $entry;
                    $this->logDropped('sub_rule could not be evaluated and was SKIPPED; its siblings still apply.', $entry);
                }
            }
        }

        return ['passed' => $passed, 'sub_rule' => $subResults];
    }

    /** @return array<string, mixed> the sub-rule's own fields, plus `passed` */
    private function evaluateSubRule(stdClass $sub, int $ruleId): array
    {
        $values = [];
        foreach (is_array($sub->depends ?? null) ? $sub->depends : [] as $dep) {
            array_push($values, ...array_map(Values::oneValue(...), $this->evalMethods->getPropertyByPath($dep)));
        }

        $operator = (string) ($sub->operator_name ?? '');
        if (!$this->evalMethods->supports($operator)) {
            throw new LogicTapcraftEngineError("Unsupported sub_rule operator: $operator", 'unsupported_operator', ['operator' => $operator]);
        }
        $this->refuseUnavailable(is_array($sub->depends ?? null) ? $sub->depends : [], $sub->criteria ?? null);

        $this->refuseNothingToJudge($operator, is_array($sub->depends ?? null) ? $sub->depends : []);
        $passed = $this->evalMethods->run($operator, $values, $sub->criteria ?? null);
        if ($this->debug) {
            $this->logger->debug('sub_rule evaluated:', ['rule' => ['id' => $ruleId, 'sequence' => $sub->sequence], 'operator' => $operator,
                'depends' => $sub->depends ?? null, 'read' => $values, 'criteria' => $sub->criteria ?? null, 'passed' => $passed]
                + $this->checkedAndReferences(is_array($sub->depends ?? null) ? $sub->depends : [], $operator, $sub->criteria ?? null)
                + self::outcomeMessage(($passed ? $sub->on_pass ?? null : $sub->on_fail ?? null), $passed, $sub->pass ?? null, $sub->fail ?? null, $sub->warn ?? null));
        }
        // array_replace(), never a spread: a key of the adopter's that is a number ("7") keeps its name.
        return array_replace(get_object_vars($sub), ['passed' => $passed]);
    }

    /**
     * Gathers the warnings and reaches the verdict.
     *
     * @param list<array<string, mixed>> $results
     * @param list<array<string, mixed>> $engineErrors
     * @return array<string, mixed>
     */
    private function finalEvaluationSummary(array $results, array $engineErrors): array
    {
        $warnBranchTaken = static fn(array $node): bool =>
            (($node['passed'] ?? null) === false && ($node['on_fail'] ?? null) === 'WARN')
            || (($node['passed'] ?? null) === true && ($node['on_pass'] ?? null) === 'WARN');
        // Every result here is usable: a WARN always has its message, since Rule refuses one without.
        $usable = $results;

        $warnings = [];
        foreach ($usable as $parent) {
            if ($warnBranchTaken($parent)) {
                $warnings[] = [
                    'level' => 'parent',
                    'when' => $parent['passed'] ? 'on_pass' : 'on_fail',
                    'rule_id' => $parent['id'],
                    'sequence' => $parent['sequence'],
                    'type' => $parent['type'],
                    'area' => $parent['area'],
                    'message' => Values::string($parent['warn']),
                ];
            }
            foreach ($parent['sub_rule'] as $sub) {
                // An inactive sub-rule's pass is a default: it warns of nothing.
                if (!$sub['inactive'] && $warnBranchTaken($sub)) {
                    $warnings[] = [
                        'level' => 'sub_rule',
                        'when' => $sub['passed'] ? 'on_pass' : 'on_fail',
                        'rule_id' => $parent['id'],
                        'sequence' => $sub['sequence'],
                        'type' => $parent['type'],
                        'area' => $parent['area'],
                        'depends' => $sub['depends'] ?? null,
                        'message' => Values::string($sub['warn']),
                    ];
                }
            }
        }

        $summary = $this->setConclusion($usable, $warnings, $this->triggeredReactions($usable));
        if ($engineErrors !== []) {
            // Both at once, deliberately: a rule that restricted still restricts, while engine_error
            // reports the rules that couldn't be evaluated. A caller reports it, never treats it as a verdict.
            $summary['engine_error'] = ['message' => self::droppedLine($engineErrors), 'dropped' => $engineErrors];
        }
        return $summary;
    }

    /**
     * The reactions the outcomes triggered, in order: each usable parent's whose on_condition matches
     * its outcome, then (sub-rules run only when the parent passed) each sub-rule's. Each is the
     * reaction as stored, plus where it came from: `sequence`, the parent's (5) or the sub-rule's own (5.1).
     *
     * @param list<array<string, mixed>> $usable
     * @return list<array<string, mixed>>
     */
    private function triggeredReactions(array $usable): array
    {
        $triggered = [];
        $collect = static function (?array $reactions, bool $passed, int|float $sequence) use (&$triggered): void {
            $when = $passed ? 'on_pass' : 'on_fail';
            foreach ($reactions ?? [] as $reaction) {
                if ($reaction->on_condition === $when) {
                    $triggered[] = array_replace(get_object_vars($reaction), ['sequence' => $sequence]);
                }
            }
        };
        foreach ($usable as $parent) {
            $collect($parent['reaction'], $parent['passed'], $parent['sequence']);
            foreach ($parent['sub_rule'] as $sub) {
                // An inactive sub-rule's pass is a default: it triggers nothing.
                if ($sub['inactive']) {
                    continue;
                }
                $collect($sub['reaction'] ?? null, $sub['passed'], $sub['sequence']);
            }
        }
        return $triggered;
    }

    /**
     * The rules and sub-rules that failed and blocked nothing, by what their failure did: a WARN warned, a
     * LOG only logged. A parent counts when it failed; a sub-rule only when it ran (its parent passed, and
     * it is switched on) and failed. The verdict never reads them: they let the author tell a set that
     * passed cleanly from one that passed over failures. Mirrors failedWithoutBlocking() in engine/conclusion.js.
     *
     * @param list<array<string, mixed>> $evaluations
     * @return array{warned: int, logged: int}
     */
    private static function failedWithoutBlocking(array $evaluations): array
    {
        $counts = ['warned' => 0, 'logged' => 0];
        $count = static function (array $node) use (&$counts): void {
            if (($node['passed'] ?? null) !== false) {
                return;
            }
            match ($node['on_fail'] ?? null) {
                'WARN' => $counts['warned']++,
                'LOG' => $counts['logged']++,
                default => null,
            };
        };
        foreach ($evaluations as $parent) {
            $count($parent);
            if (($parent['passed'] ?? null) === true) {
                foreach ($parent['sub_rule'] as $sub) {
                    if (!$sub['inactive']) {
                        $count($sub);
                    }
                }
            }
        }
        return $counts;
    }

    /**
     * The first failed RESTRICT decides: a parent before its own sub-rules, in the order evaluated (sequence order).
     *
     * @param list<array<string, mixed>> $evaluations
     * @param list<array<string, mixed>> $warnings
     * @param list<array<string, mixed>> $reactions
     * @return array<string, mixed>
     */
    private function setConclusion(array $evaluations, array $warnings, array $reactions): array
    {
        $summary = [
            'success' => true,
            'conclusion_by' => null,
            'conclusion_notice' => $evaluations !== [] ? 'These Tap Rules Passed.' : null,
            'evaluations' => $evaluations,
            'warnings' => $warnings,
            'failed_without_blocking' => self::failedWithoutBlocking($evaluations),
            'reactions' => $reactions,
        ];

        foreach ($evaluations as $parent) {
            if ($parent['passed'] === false && $parent['on_fail'] === 'RESTRICT') {
                return [...$summary, 'success' => false, 'conclusion_by' => $parent['sequence'], 'conclusion_notice' => $parent['fail']];
            }
            if ($parent['passed'] === true) {
                foreach ($parent['sub_rule'] as $sub) {
                    if (($sub['passed'] ?? null) === false && ($sub['on_fail'] ?? null) === 'RESTRICT') {
                        return [...$summary, 'success' => false, 'conclusion_by' => $sub['sequence'], 'conclusion_notice' => $sub['fail'] ?? null];
                    }
                }
            }
        }
        return $summary;
    }

    /** Array.prototype.flat(): one level. */
    private function flattenOnce(array $values): array
    {
        $out = [];
        foreach ($values as $v) {
            if (is_array($v)) {
                array_push($out, ...$v);
            } else {
                $out[] = $v;
            }
        }
        return $out;
    }

    /** A readable reason, never empty. */
    /**
     * True for a rule that says it is switched off: a Rule whose active is false, or a row whose active
     * is 0, false or "0". It is checked before anything else in the row is read, so such a rule never
     * reaches an evaluation: not the result, its reactions or engine_error, even when the rest of the
     * row is broken. A row with no active is read, and refused (row_refused): active is required. An
     * active Rule refuses (null, "yes", 2) is not inactive: the row
     * is read, and refused. Mirrors inactive() in the JS engine's engine/evaluate.js.
     */
    private static function inactive(mixed $row): bool
    {
        if ($row instanceof Rule) {
            return !$row->active;
        }
        if (!is_array($row)) {
            return false;
        }
        // 0.0 too: JSON's 0.0 is a float here and plain 0 in JavaScript.
        return in_array($row['active'] ?? null, [0, 0.0, false, '0'], true);
    }

    /**
     * A rule as given, or a stored row read through Rule::fromArray().
     *
     * @throws LogicTapcraftEngineError when the row is not an object of columns
     */
    private static function read(mixed $row): Rule
    {
        if ($row instanceof Rule) {
            return $row;
        }
        if (!is_array($row)) {
            throw new LogicTapcraftEngineError('the row is not an object of columns');
        }
        return Rule::fromArray($row);
    }

    /**
     * One entry of engine_error's `dropped`, as the JS engine's dropped() builds it. A context with
     * nothing in it is an object in JSON, never a list.
     *
     * @param array{id: ?int, sequence: int|float|null} $rule a sub-rule's sequence is its own (5.1)
     * @param array<string, mixed> $context
     * @return array{rule: array{id: ?int, sequence: int|float|null}, reason: string, message: string, context: array<string, mixed>|stdClass}
     */
    private static function dropped(array $rule, string $reason, string $message, array $context): array
    {
        return ['rule' => $rule, 'reason' => $reason, 'message' => $message, 'context' => $context === [] ? new stdClass() : $context];
    }

    /**
     * A dropped rule as an ERROR line carries it: the rule, the reason and the context's names (source,
     * fields, column, reads). The message is left out, and so are the criteria a source was loaded with
     * and its detail: they hold data, or the rule's own stored text, and are on the DEBUG line beside it.
     * logDropped() in engine/conclusion.js.
     *
     * @param array{rule: array<string, mixed>, reason: string, message: string, context: array<string, mixed>|stdClass} $entry
     */
    private function logDropped(string $message, array $entry): void
    {
        $names = is_array($entry['context']) ? array_diff_key($entry['context'], ['criteria' => true, 'detail' => true]) : [];
        $this->logger->error($message, ['rule' => $entry['rule'], 'reason' => $entry['reason'], 'context' => $names === [] ? new stdClass() : $names]);
        $this->logger->debug('The rule dropped, in full:', $entry);
    }

    /**
     * engine_error's message: "2 rules and 1 sub-rule dropped out of the evaluation".
     *
     * @param list<array<string, mixed>> $dropped
     */
    private static function droppedLine(array $dropped): string
    {
        // A sub-rule's sequence has a fractional part (5.1); a parent's is whole.
        $subs = count(array_filter($dropped, static fn(array $d): bool => is_float($d['rule']['sequence'])));
        $rules = count($dropped) - $subs;
        $parts = [];
        if ($rules > 0) {
            $parts[] = $rules . ($rules === 1 ? ' rule' : ' rules');
        }
        if ($subs > 0) {
            $parts[] = $subs . ($subs === 1 ? ' sub-rule' : ' sub-rules');
        }
        return implode(' and ', $parts) . ' dropped out of the evaluation';
    }

    /**
     * The reason code and context of what a rule threw.
     *
     * @return array{string, array<string, mixed>}
     */
    private static function classify(Throwable $e): array
    {
        return match (true) {
            $e instanceof LogicTapcraftEngineError => [$e->reason, $e->context],
            $e instanceof UnreadableBoundException => ['blank_reference', ['path' => $e->path]],
            $e instanceof MissingFieldException => ['field_missing', ['fields' => $e->paths]],
            $e instanceof BlankFieldException => ['field_blank', ['fields' => $e->paths]],
            default => ['evaluation_failed', []],
        };
    }

    /**
     * The id and sequence of a row that could not be read: each a whole number as given ("3.000" too), up
     * to what Rule reads (an id to 2^53 - 1, a sequence to Rule::MOST_RULES), or null.
     *
     * @return array{id: ?int, sequence: ?int}
     */
    private static function rowRef(mixed $row): array
    {
        if ($row instanceof Rule) {
            return ['id' => $row->id, 'sequence' => $row->sequence];
        }
        // A whole float too, as Rule reads it: JSON's 2.0 is a float here and plain 2 in JavaScript. A
        // number past what Rule reads (an id past 2^53 - 1, a sequence past MOST_RULES) is unreadable,
        // compared before any cast, so neither port reads a different number than the other.
        if (!is_array($row)) {
            return ['id' => null, 'sequence' => null];
        }
        return ['id' => self::whole($row['id'] ?? null, Rule::MAX_SAFE_INTEGER), 'sequence' => self::whole($row['sequence'] ?? null, Rule::MOST_RULES)];
    }

    /** $v as a whole number no larger than $most, or null: rowRef()'s reading of an id or a sequence. */
    private static function whole(mixed $v, int $most): ?int
    {
        $n = match (true) {
            is_int($v) => $v,
            is_float($v) && is_finite($v) && floor($v) === $v => $v,
            is_string($v) && preg_match('/^\d+(\.0{1,3})?$/D', $v) === 1 => (float) $v,
            default => null,
        };
        return $n === null || $n > $most ? null : (int) $n;
    }

    /** The column a Rule refusal names ("Invalid criteria value: …" is criteria), or null. */
    private static function refusedColumn(string $refusal): ?string
    {
        if (preg_match('/^Invalid ([\w.]+) value\b/', $refusal, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/^(sub_rule|Reaction) (?:is )?missing required key: (\w+)/', $refusal, $m) === 1) {
            return strtolower($m[1]) . '.' . $m[2];
        }
        return null;
    }

    /**
     * What engine_error says went wrong: the message of an exception LogicTapcraft threw
     * (LogicTapcraftException: a rule refused, a field missing, a pattern that could not be matched); a
     * foreign one's (a database's, a host's, PHP's own) only with the config's debug on, else the fixed
     * $fallback. Never blank. errors.js failureDetail() in the JS port.
     */
    public static function failureDetail(Throwable $e, string $fallback, bool $debug): string
    {
        $message = trim($e->getMessage());
        return $message !== '' && ($e instanceof LogicTapcraftException || $debug) ? $message : $fallback;
    }
}
