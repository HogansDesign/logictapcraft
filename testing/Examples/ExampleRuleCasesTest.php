<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Examples;

use LogicTapcraft\Testing\RuleCasesTestCase;

/**
 * The rule cases check, held to the package's worked rules (examples/): four taps' rules, STATUS · APPROVED,
 * STATUS · READY_FOR_PAYROLL, ACTION · FORM_LOAD and ACTION · REVIEW_OPEN, their cases in examples/cases/ and
 * their results in examples/results/. Copy it for your own rules: name your rules folder in rulesFolder().
 * It gives no handlers(), so READY_FOR_PAYROLL's call is recorded as a 501 receipt, as
 * vendor/bin/logictapcraft-cases records it: give fakes in yours only when every run of your cases has them.
 */
class ExampleRuleCasesTest extends RuleCasesTestCase
{
    protected function rulesFolder(): string
    {
        return __DIR__ . '/../../examples';
    }
}
