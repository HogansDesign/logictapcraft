<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Repositories;

use JsonException;
use LogicTapcraft\Exceptions\LogicTapcraftEngineError;
use RuntimeException;
use stdClass;

/**
 * A read-only rule source over one rule file: {"rules": [...]}, each rule as written (the
 * form the demo's rules.json holds). It answers the rows of a (type, area) in the file's order, read
 * fresh on each call, so a file edited by hand is read as it now is.
 * Nothing is written. The demo runs on it; a host with no database may too. Mirrors the JS engine's
 * createFileRuleSource() (public/js/browser/FileRuleSource.js): both read a file alike, and refuse a file
 * that is not one with the same message.
 *
 *   $rules = new FileRuleSource(__DIR__ . '/rules/time-off.json');
 *   (new EvaluationController($rules, $dataSources, $logger))->handle($body);
 *
 * A file that is not one is refused, with the same message in both ports: not JSON, not an object, no
 * list of rules, or an entry that is not a rule (an object). What is wrong with its shape is Tapcraft's own error, so an
 * evaluation's engine_error says it, as the browser's does; a file missing or not JSON names its path, so that stays in the log. Each row is read as JSON reads in
 * JavaScript, its objects kept (a stdClass under the row's own keys), so a value the JS port refuses
 * as an object ("reaction": {}, "criteria": {"0": 180}) is refused here too, never read as a list.
 * A row the engine refuses drops out alone, as a stored one does.
 */
final class FileRuleSource implements RuleSourceInterface
{
    public function __construct(private readonly string $file)
    {
    }

    /** @throws RuntimeException when the file cannot be read or is not a rule file */
    public function tapRules(string $type, string $area): array
    {
        $text = is_file($this->file) ? file_get_contents($this->file) : false;
        if ($text === false) {
            throw new RuntimeException("The rule file {$this->file} could not be read.");
        }
        try {
            $file = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            // Half a character escaped (\ud800): JSON.parse takes it, so both ports refuse it in these words.
            throw $e->getCode() === JSON_ERROR_UTF16 ? new LogicTapcraftEngineError(self::LONE_SURROGATE)
                : new RuntimeException("The rule file {$this->file} is not JSON: {$e->getMessage()}.", 0, $e);
        }
        $problem = self::problem($file);
        if ($problem !== null) {
            throw new LogicTapcraftEngineError($problem);
        }
        // The row's own keys as an array, as the interface answers; what is under them stays as JSON
        // reads it in JavaScript: an object a stdClass, a list a list.
        $rows = array_map(static fn(stdClass $rule): array => get_object_vars($rule), $file->rules);
        return array_values(array_filter($rows, static fn(array $r): bool => ($r['type'] ?? null) === $type && ($r['area'] ?? null) === $area));
    }

    /** A file holding half a character (a lone surrogate escaped): refused in the JS port's words. */
    public const string LONE_SURROGATE = 'A rule file\'s text is not valid Unicode: it holds half a character (a lone surrogate, as \\ud800).';

    /** What is wrong with a decoded rule file (objects kept), or null. The JS port's words are the same. */
    public static function problem(mixed $file): ?string
    {
        if (!$file instanceof stdClass || !property_exists($file, 'rules') || !is_array($file->rules)) {
            return 'A rule file is a JSON object whose "rules" is a list of rules.';
        }
        foreach ($file->rules as $i => $rule) {
            if (!$rule instanceof stdClass) {
                return "A rule file's rules are objects: rules.$i is " . json_encode($rule, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '.';
            }
        }
        return null;
    }
}
