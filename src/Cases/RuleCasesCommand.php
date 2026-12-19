<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Cases;

/**
 * The rule cases check with PHP alone, no PHPUnit: vendor/bin/logictapcraft-cases.
 *
 *   vendor/bin/logictapcraft-cases rules/              checks every case, as RuleCasesTestCase does
 *   vendor/bin/logictapcraft-cases --record rules/     records each set's results, and checks every expect
 *
 * It prints the same report as the JS check's formatReport() and exits 0 when every check passes, 1
 * when one fails, 2 when it is asked wrongly. LOGICTAPCRAFT_CASES_RECORD=1 records as --record does. No call
 * reaction reaches a handler: each receipt says 501.
 */
final class RuleCasesCommand
{
    public const string USAGE = 'usage: logictapcraft-cases [--record] <rules-folder>';

    /**
     * @param list<string> $args the arguments after the command's name
     * @return array{code: int, out: string, err: string} the exit code, and what to print on stdout and stderr
     */
    public static function run(array $args): array
    {
        $record = false;
        $folders = [];
        foreach ($args as $arg) {
            if ($arg === '--record') {
                $record = true;
            } elseif (str_starts_with($arg, '-')) {
                return ['code' => 2, 'out' => '', 'err' => "logictapcraft-cases: no option {$arg}\n" . self::USAGE . "\n"];
            } else {
                $folders[] = $arg;
            }
        }
        if (count($folders) !== 1) {
            return ['code' => 2, 'out' => '', 'err' => "logictapcraft-cases: name one rules folder\n" . self::USAGE . "\n"];
        }
        $rules = RuleCases::fromFolder($folders[0]);
        $report = $rules->report([], $record || RuleCases::recording());
        $cases = array_sum(array_map(static fn(string $set): int => count($rules->cases($set)), $rules->sets()));
        $out = "LogicTapcraft rule cases: {$folders[0]} (" . count($rules->sets()) . ' sets, ' . $cases . " cases)\n"
            . RuleCases::formatReport($report) . "\n";
        foreach ($report['recorded'] as $path) {
            $out .= "recorded: {$path}\n";
        }
        return ['code' => $report['ok'] ? 0 : 1, 'out' => $out, 'err' => ''];
    }
}
