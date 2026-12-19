<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Examples;

use LogicTapcraft\Access\AccessControlInterface;
use LogicTapcraft\Config\LogicTapcraftConfig;
use LogicTapcraft\Config\Services;
use LogicTapcraft\Controllers\EvaluationController;
use LogicTapcraft\DataSources\FileDataSource;
use LogicTapcraft\DataSources\MemoryCache;
use LogicTapcraft\Repositories\FileRuleSource;
use LogicTapcraft\Services\DataSourceService;
use LogicTapcraft\Testing\WiringContractTestCase;
use Psr\Log\NullLogger;

/**
 * The wiring check held to a host wired from the package's own pieces: a configuration in the
 * template's form (the rules in a file, three levels of access), an EvaluationController over a rule
 * file (wiring-rules.json) and a FileDataSource of each office's policy (data/), and the shipped
 * ConfiguredAccessControl. Copy it for your host: build each piece as your host builds it, and list who
 * may and may not use each section.
 */
final class StarterWiringContractTest extends WiringContractTestCase
{
    protected function evaluation(): EvaluationController
    {
        $dataSources = (new DataSourceService(new NullLogger(), new MemoryCache()))
            ->register(new FileDataSource('policy', __DIR__ . '/data', 'policy-{office}.json'));
        return new EvaluationController(new FileRuleSource(__DIR__ . '/wiring-rules.json'), $dataSources, new NullLogger());
    }

    protected function request(): array
    {
        return [
            'type' => 'FORM_LOAD',
            'area' => 'TIME_OFF_REQUEST',
            'data_sources' => ['request' => ['days' => 6]],
            'load' => ['policy' => ['office' => 'harbor']],
        ];
    }

    /** A configuration as a host's file returns it, in the template's form: here, inline. */
    protected function config(): mixed
    {
        return [
            'rules' => ['store' => 'files', 'file' => sys_get_temp_dir() . '/logictapcraft-wiring-check-rules.json'],
            'debug' => false,
            'dataSources' => ['folder' => __DIR__ . '/data'],
            'access' => [
                'levels' => ['DEMO', 'PRACTICE', 'ADMIN'],
                'users' => ['visitor@example.com' => 'DEMO', 'learner@example.com' => 'PRACTICE', 'manager@example.com' => 'ADMIN'],
                'sections' => ['demo' => 'DEMO', 'practice' => 'PRACTICE', 'rules' => 'ADMIN'],
            ],
        ];
    }

    protected function access(string $user): AccessControlInterface
    {
        return (new Services(LogicTapcraftConfig::fromArray($this->config())))->access(static fn(): string => $user);
    }

    /** Each section, with a user whose level reaches it, read from the config's access by level. */
    protected function allowed(): array
    {
        return $this->pairs(static fn(int $grant, int $needs): bool => $grant >= $needs);
    }

    /** Each section, with a user whose level falls short of it. */
    protected function refused(): array
    {
        return $this->pairs(static fn(int $grant, int $needs): bool => $grant < $needs);
    }

    /** @return list<array{string, string}> one [user, section] pair per section the test finds a user for */
    private function pairs(\Closure $fits): array
    {
        $access = $this->config()['access'];
        $rank = array_flip($access['levels']);
        $pairs = [];
        foreach ($access['sections'] as $section => $level) {
            foreach ($access['users'] as $user => $grant) {
                if ($fits($rank[$grant], $rank[$level])) {
                    $pairs[] = [$user, $section];
                    break;
                }
            }
        }
        return $pairs;
    }
}
