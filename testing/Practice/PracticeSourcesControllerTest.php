<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Practice;

use DateTimeImmutable;
use LogicTapcraft\Controllers\PracticeSourcesController;
use LogicTapcraft\DataSources\Common\ShelvedSource;
use LogicTapcraft\DataSources\Common\Tuning;
use LogicTapcraft\DataSources\DataSourceInterface;
use LogicTapcraft\DataSources\FileDataSource;
use LogicTapcraft\DataSources\TapcraftSourceInterface;
use LogicTapcraft\Exceptions\DataSourceException;
use LogicTapcraft\Repositories\JsonFilePracticeDataRepository;
use LogicTapcraft\Repositories\JsonFileRuleRepository;
use LogicTapcraft\Services\DataSourceService;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * LogicTapcraft\Controllers\PracticeSourcesController: the Tapcraft Sources among the data sources a host registers
 * (TapcraftSourceInterface), listed (GET sources) and imported (POST source): the worked rules as copies, each switched
 * on, the source's answer and its sample as the author's data. Over a practice store, its data source and a rules folder in
 * the test's own files.
 */
final class PracticeSourcesControllerTest extends PracticeTestCase
{
    private const string JSON = 'application/json';

    private JsonFileRuleRepository $rules;
    private JsonFilePracticeDataRepository $data;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rules = new JsonFileRuleRepository($this->scratch() . '/practice.json');
        $this->data = new JsonFilePracticeDataRepository($this->scratch() . '/practice.data.json', $this->rules,
            static fn(): DateTimeImmutable => new DateTimeImmutable('2026-12-20 12:00:00 UTC'));
    }

    /** A rules folder of one set, CRATE · LOAD: a crate goes on the truck only under its weight limit. */
    private function folder(): string
    {
        $rule = ['active' => 0, 'type' => 'CRATE', 'area' => 'LOAD', 'sequence' => 1, 'target' => ['crate.kg'], 'operator_name' => 'num_<=',
            'criteria' => ['{{ limits.kg }}'], 'sub_rule' => null, 'on_fail' => 'RESTRICT', 'on_pass' => 'CONTINUE', 'reaction' => null,
            'pass' => 'The crate is within the limit.', 'fail' => 'The crate is over the limit.', 'warn' => '', 'description' => 'A crate over the limit stays.'];
        $this->scratch('worked/rules/LOAD-01-limit/rule_definition.json', json_encode($rule, JSON_PRETTY_PRINT));
        $this->scratch('worked/rules/cases/CRATE/LOAD.json', json_encode(['today' => '2026-12-20', 'cases' => [['name' => 'light', 'data_sources' => ['crate' => ['kg' => 5], 'limits' => ['kg' => 10]],
            'expect' => ['success' => true, 'conclusion_by' => null, 'passed' => [true], 'dropped' => [], 'reactions' => []]]]]));
        return $this->scratch() . '/worked/rules';
    }

    /** A source of a crate's limits that is a Tapcraft Source, with the rules above; $answer null: it can't answer just now. */
    private function depot(?array $answer = ['kg' => 10]): TapcraftSourceInterface
    {
        return new class ($answer, $this->folder()) implements TapcraftSourceInterface {
            public ?string $asked = null;

            public function __construct(private readonly ?array $answer, private readonly string $folder)
            {
            }

            public function getName(): string
            {
                return 'limits';
            }

            public function fetch(array $criteria = []): array
            {
                $this->asked = $criteria['foreign_key'] ?? null;
                return $this->answer ?? throw DataSourceException::fetchFailed('limits', new RuntimeException('the depot did not answer'));
            }

            public function getCacheKey(array $criteria): string
            {
                return (string) ($criteria['foreign_key'] ?? '');
            }

            public function getCacheTTL(): int
            {
                return 0;
            }

            public function validate(array $criteria): array
            {
                return [];
            }

            public function provider(): string
            {
                return 'Depot';
            }

            public function workedRules(): string
            {
                return $this->folder;
            }

            public function sampleKey(): string
            {
                return 'north';
            }

            public function sample(array $answer): array
            {
                return ['crate' => ['kg' => $answer['kg'] - 2]];
            }
        };
    }

    /** A Tapcraft Source that answers from the Shelf (ShelvedSource), and fails as $e says. */
    private function shelved(DataSourceException $e): TapcraftSourceInterface
    {
        return new class ($e, $this->folder()) implements TapcraftSourceInterface, ShelvedSource {
            public function __construct(private readonly DataSourceException $e, private readonly string $folder)
            {
            }

            public function getName(): string
            {
                return 'limits';
            }

            public function keys(): array
            {
                return ['north'];
            }

            public function tuning(): Tuning
            {
                return new Tuning(freshFor: 60, keepFor: 600, timeout: 1, breakAfter: 1, breakFor: 60);
            }

            public function fetch(array $criteria = []): array
            {
                throw $this->e;
            }

            public function getCacheKey(array $criteria): string
            {
                return '';
            }

            public function getCacheTTL(): int
            {
                return 0;
            }

            public function validate(array $criteria): array
            {
                return [];
            }

            public function provider(): string
            {
                return 'Depot';
            }

            public function workedRules(): string
            {
                return $this->folder;
            }

            public function sampleKey(): string
            {
                return 'north';
            }

            public function sample(array $answer): array
            {
                return [];
            }
        };
    }

    private function controller(?DataSourceService $sources, ?string $user = null): PracticeSourcesController
    {
        return new PracticeSourcesController($this->rules, $this->data, $this->access($user), $this->logger, $sources);
    }

    private function sources(DataSourceInterface ...$sources): DataSourceService
    {
        $service = new DataSourceService($this->logger);
        foreach ($sources as $source) {
            $service->register($source);
        }
        return $service;
    }

    #[Test]
    public function theTapcraftSourcesAreTheOnesThatOptInAndNoOther(): void
    {
        $plain = new FileDataSource('employee', $this->scratch(), 'employee.json');

        self::assertSame([200, ['sources' => [['source' => 'limits', 'provider' => 'Depot', 'sets' => ['CRATE · LOAD']]], 'sandbox' => false]],
            $this->controller($this->sources($plain, $this->depot()))->handle('GET', 'sources'), 'a source that does not opt in is never offered');
        self::assertSame([200, ['sources' => [], 'sandbox' => false]], $this->controller($this->sources($plain))->handle('GET', 'sources'), 'none offers one: none listed');
        self::assertSame([200, ['sources' => [], 'sandbox' => false]], $this->controller(null)->handle('GET', 'sources'), 'no data sources given: none listed');
    }

    #[Test]
    public function itsWorkedRulesAreImportedAsCopiesSwitchedOnWithItsAnswerAndItsSample(): void
    {
        $source = $this->depot();
        [$status, $body] = $this->controller($this->sources($source))->handle('POST', 'source', '{"source": "limits"}', self::JSON);

        self::assertSame(200, $status);
        self::assertSame('north', $source->asked, 'the source is asked for its sample key, as a tap asks it');
        self::assertSame(['source' => 'limits', 'provider' => 'Depot', 'sets' => ['CRATE · LOAD']], $body['source']);
        $saved = $this->rules->tapRules('CRATE_COPY', 'LOAD_COPY');
        self::assertCount(1, $saved, 'the set imported as a copy');
        self::assertSame([1, ['crate.kg']], [(int) $saved[0]['active'], $saved[0]['target']], 'switched on, ready to run');
        self::assertSame(['crate' => ['kg' => 8], 'limits' => ['kg' => 10]], self::sorted(json_decode(json_encode($this->data->find(self::user())['data']), true)),
            'the source\'s answer beside the sample made from it');
    }

    #[Test]
    public function aSourceThatCantAnswerImportsNothing(): void
    {
        [$status, $body] = $this->controller($this->sources($this->depot(null)))->handle('POST', 'source', '{"source": "limits"}', self::JSON);

        self::assertSame([503, 'fetch_failed', 'limits', 'Depot'], [$status, $body['reason'], $body['source'], $body['provider']], 'the source named');
        self::assertSame('The data source "limits" could not be read; the cause is in the server log. Nothing was imported.', $body['error']);
        self::assertFalse($body['refreshable'], 'it asks its provider itself: there is no copy to refresh');
        self::assertSame(['A Tapcraft Source could not be read for the Practice Lane.'], $this->logger->messages('error'), 'and the cause is in the log, as the answer says');
        $logged = $this->logger->records[array_key_last($this->logger->records)]['context'];
        self::assertSame(['limits', 'fetch_failed'], [$logged['source'], $logged['reason']]);
        self::assertSame([], $this->rules->tapRules('CRATE_COPY', 'LOAD_COPY'), 'no rule saved');
        self::assertNull($this->data->find(self::user()), 'no data source made');
    }

    /** A source that answers from the Shelf, with no copy there, is one a refresh can help: the answer says so. Any other failure of it is not. */
    #[Test]
    public function onlyASourceWithACopyToRefreshIsSaidToBeRefreshable(): void
    {
        $failing = function (DataSourceException $e): array {
            $shelved = $this->shelved($e);
            return $this->controller($this->sources($shelved))->handle('POST', 'source', '{"source": "limits"}', self::JSON);
        };

        [$status, $body] = $failing(DataSourceException::fetchFailed('limits', new RuntimeException('no copy')));
        self::assertSame([503, true], [$status, $body['refreshable']]);
        self::assertSame('Depot could not be read: no copy of it is kept, or the one kept could not be read, so nothing was imported. Refresh it, then import again.', $body['error']);

        [$status, $body] = $failing(DataSourceException::noRecord('limits', 'no such depot.'));
        self::assertSame([503, false], [$status, $body['refreshable']], 'a refresh brings no record it does not have');
        self::assertSame('The data source "limits" has nothing for this request: no such depot. Nothing was imported.', $body['error']);
    }

    #[Test]
    public function aRequestThatNamesNoTapcraftSourceIsRefused(): void
    {
        $controller = $this->controller($this->sources($this->depot()));

        self::assertSame([404, 'unknown_source'], [($r = $controller->handle('POST', 'source', '{"source": "weather"}', self::JSON))[0], $r[1]['reason']]);
        self::assertSame(400, $controller->handle('POST', 'source', '{"name": "limits"}', self::JSON)[0], 'no source named');
        self::assertSame(415, $controller->handle('POST', 'source', '{"source": "limits"}', 'text/plain')[0], 'not JSON');
        self::assertSame([405, 'method_not_allowed'], [($r = $controller->handle('POST', 'sources'))[0], $r[1]['reason']]);
        self::assertSame([405, 'method_not_allowed'], [($r = $controller->handle('GET', 'source'))[0], $r[1]['reason']]);
    }

    #[Test]
    public function aUserTheLaneDoesNotLetInGetsNothing(): void
    {
        $source = $this->depot();
        $controller = $this->controller($this->sources($source), self::userFor('demo'));

        self::assertSame(403, $controller->handle('GET', 'sources')[0]);
        self::assertSame(403, $controller->handle('POST', 'source', '{"source": "limits"}', self::JSON)[0]);
        self::assertNull($source->asked, 'the source is never asked');
    }

    /** @param array<string, mixed> $data */
    private static function sorted(array $data): array
    {
        ksort($data);
        return $data;
    }
}
