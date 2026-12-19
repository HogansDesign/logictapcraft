<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Examples;

use LogicTapcraft\Repositories\JsonFileRuleRepository;
use LogicTapcraft\Testing\RuleRepositoryContractTestCase;

/**
 * The rule store check, with the update the Rule Editor makes (RuleRepositoryContractTestCase), held to
 * the package's own JsonFileRuleRepository: a new, empty rules file for each
 * check, removed after it. Copy it for a store of your own: build your store, empty, in store() (a fresh
 * test table, a truncated one, a new file), and clear it away in tearDown().
 */
class JsonFileRuleStoreContractTest extends RuleRepositoryContractTestCase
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
        $file = rtrim($this->folder(), '/') . '/logictapcraft-store-check-' . bin2hex(random_bytes(8)) . '.json';
        $this->files[] = $file;
        return new JsonFileRuleRepository($file);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->files = [];
    }
}
