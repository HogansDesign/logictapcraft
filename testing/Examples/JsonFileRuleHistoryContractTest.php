<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Examples;

use LogicTapcraft\Repositories\JsonFileRuleRepository;
use LogicTapcraft\Testing\RuleHistoryContractTestCase;

/**
 * The rule history check (RuleHistoryContractTestCase), held to the package's own JsonFileRuleRepository: a
 * new, empty rules file for each check, removed after it. Copy it for a store of your own that keeps history.
 */
class JsonFileRuleHistoryContractTest extends RuleHistoryContractTestCase
{
    /** @var list<string> */
    private array $files = [];

    /** Where the rules files are made: the system's temporary folder, unless a subclass says another. */
    protected function folder(): string
    {
        return sys_get_temp_dir();
    }

    protected function store(): JsonFileRuleRepository
    {
        $file = rtrim($this->folder(), '/') . '/logictapcraft-history-check-' . bin2hex(random_bytes(8)) . '.json';
        $this->files[] = $file;
        return new JsonFileRuleRepository($file);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            foreach ([$file, "$file.lock"] as $made) {
                if (is_file($made)) {
                    unlink($made);
                }
            }
        }
        $this->files = [];
    }
}
