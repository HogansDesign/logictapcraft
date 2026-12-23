<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Practice;

use LogicTapcraft\Controllers\PracticeController;
use LogicTapcraft\Hits\RuleHitsInterface;
use LogicTapcraft\Hits\Run;
use LogicTapcraft\Logging\DebugGate;
use LogicTapcraft\Repositories\JsonFilePracticeDataRepository;
use LogicTapcraft\Repositories\JsonFileRuleRepository;
use LogicTapcraft\Repositories\PracticeDataRepositoryInterface;
use LogicTapcraft\Repositories\RuleRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * LogicTapcraft\Controllers\PracticeController: the Practice Lane's routes over the practice store and its data
 * source, as [status, body], each store a file of the test's own; the rules' store beside it is never touched.
 */
final class PracticeControllerTest extends PracticeTestCase
{
    private const string JSON = 'application/json';

    /** A gate (order.number has a value) and one check (order.total at most 500, RESTRICT), as Copy as a new rule writes one. */
    private const array RULE = [
        'active' => 1, 'type' => 'LTC_PRACTICE', 'area' => 'PRACTICE_LANE', 'sequence' => 1,
        'target' => ['order.number'], 'operator_name' => 'exists', 'criteria' => null,
        'on_fail' => 'LOG', 'on_pass' => 'CONTINUE', 'reaction' => null,
        'pass' => 'order.number has a value: on to the checks.', 'fail' => 'order.number has no value: the checks are skipped.', 'warn' => '',
        'description' => 'First, check that order.number has a value.',
        'sub_rule' => [[
            'active' => 1, 'sequence' => '1.1', 'depends' => ['order.total'], 'operator_name' => 'num_<=', 'criteria' => [500],
            'on_fail' => 'RESTRICT', 'on_pass' => 'CONTINUE', 'pass' => 'order.total is at most 500.', 'fail' => "Over 500: call O'Hogan.", 'warn' => '',
        ]],
    ];

    /** The rules' store and the practice store, with its data source: each a file in the test's scratch folder. */
    private function store(): object
    {
        $dir = $this->scratch();
        return new class ($dir) {
            public readonly RuleRepositoryInterface $rules;
            public readonly RuleRepositoryInterface $practice;
            public readonly PracticeDataRepositoryInterface $data;

            public function __construct(string $dir)
            {
                $this->rules = new JsonFileRuleRepository("$dir/rules.json");
                $this->practice = new JsonFileRuleRepository("$dir/practice.json");
                $this->data = new JsonFilePracticeDataRepository(JsonFilePracticeDataRepository::besideRules("$dir/practice.json"), $this->practice);
            }

            public function rules(): RuleRepositoryInterface
            {
                return $this->rules;
            }

            public function practice(): RuleRepositoryInterface
            {
                return $this->practice;
            }

            public function practiceData(): PracticeDataRepositoryInterface
            {
                return $this->data;
            }
        };
    }

    private function controller(object $store, ?string $user = null, ?RuleHitsInterface $hits = null): PracticeController
    {
        return new PracticeController($store->practice(), $store->practiceData(), $this->access($user), $this->logger, $hits);
    }

    /** A recorder that keeps each run it is given; or, failing, refuses every run. */
    private static function recorder(bool $fails = false): RuleHitsInterface
    {
        return new class ($fails) implements RuleHitsInterface {
            /** @var list<Run> */
            public array $runs = [];

            public function __construct(private readonly bool $fails)
            {
            }

            public function record(Run $run): void
            {
                if ($this->fails) {
                    throw new RuntimeException('the hits database is down');
                }
                $this->runs[] = $run;
            }
        };
    }

    /** Run it's browser run, as the shipped transport sends it: the practice set evaluated, timed 1250 µs, its rule 40. */
    private function browserRun(object $store): string
    {
        $store->practice()->save(self::RULE, self::user());
        [, $answer] = $this->evaluate($store, ['type' => 'LTC_PRACTICE', 'area' => 'PRACTICE_LANE', 'data_sources' => ['order' => ['number' => 'A-1001', 'total' => 750]]]);
        return (string) json_encode(['type' => 'LTC_PRACTICE', 'area' => 'PRACTICE_LANE', 'result' => $answer['data'], 'elapsed_us' => 1250,
            'rule_elapsed_us' => ['1' => 40]], JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @return array{int, array<string, mixed>} */
    private function evaluate(object $store, array $body): array
    {
        return $this->controller($store)->handle('POST', 'evaluate', (string) json_encode($body), self::JSON);
    }

    #[Test]
    public function evaluateRunsThePracticeSetOnTheDataItIsGiven(): void
    {
        $store = $this->store();
        $store->practice()->save(self::RULE, self::user());

        [$status, $body] = $this->evaluate($store, ['type' => 'LTC_PRACTICE', 'area' => 'PRACTICE_LANE', 'data_sources' => ['order' => ['number' => 'A-1001', 'total' => 750]]]);
        self::assertSame(200, $status);
        self::assertTrue($body['success'], 'the envelope');
        self::assertFalse($body['data']['success'], 'the check RESTRICTs');
        self::assertSame("Over 500: call O'Hogan.", $body['data']['conclusion_notice']);
        self::assertSame(1.1, $body['data']['conclusion_by']);

        [, $body] = $this->evaluate($store, ['type' => 'LTC_PRACTICE', 'area' => 'PRACTICE_LANE', 'data_sources' => ['order' => ['number' => 'A-1001', 'total' => 420]]]);
        self::assertTrue($body['data']['success']);
    }

    #[Test]
    public function evaluateReadsThePracticeStoreNeverTheRules(): void
    {
        $store = $this->store();
        $store->rules()->save(self::RULE, self::user());

        [$status, $body] = $this->evaluate($store, ['type' => 'LTC_PRACTICE', 'area' => 'PRACTICE_LANE', 'data_sources' => ['order' => ['number' => 'A-1001', 'total' => 750]]]);
        self::assertSame(200, $status);
        self::assertTrue($body['data']['success'], 'nothing in the practice store: nothing to stop it');
        self::assertSame([], $body['data']['evaluations']);
    }

    #[Test]
    public function aRuleSwitchedOffIsNotRun(): void
    {
        $store = $this->store();
        $store->practice()->save(['active' => 0] + self::RULE, self::user());

        [, $body] = $this->evaluate($store, ['type' => 'LTC_PRACTICE', 'area' => 'PRACTICE_LANE', 'data_sources' => ['order' => ['number' => 'A-1001', 'total' => 750]]]);
        self::assertTrue($body['data']['success']);
        self::assertSame([], $body['data']['evaluations']);
    }

    #[Test]
    public function itKnowsNoDataSourceOfItsOwn(): void
    {
        $store = $this->store();
        $store->practice()->save(self::RULE, self::user());

        [$status, $body] = $this->evaluate($store, ['type' => 'LTC_PRACTICE', 'area' => 'PRACTICE_LANE', 'load' => ['order' => ['foreign_key' => 'A-1001']]]);
        self::assertSame(200, $status);
        self::assertTrue($body['data']['success'], 'the rule that reads it drops out; nothing stops');
        self::assertSame('source_unavailable', $body['data']['engine_error']['dropped'][0]['reason']);
        self::assertSame('order', $body['data']['engine_error']['dropped'][0]['context']['source']);
    }

    #[Test]
    public function everyOtherActionIsTheEditorsOverThePracticeStore(): void
    {
        $store = $this->store();
        $store->practice()->save(self::RULE, self::user());
        $store->rules()->save(['type' => 'OTHER'] + self::RULE, self::user());

        [$status, $body] = $this->controller($store)->handle('GET', 'rules', '');
        self::assertSame(200, $status);
        self::assertSame(['LTC_PRACTICE'], array_column($body['rules'], 'type'), 'the practice store, never the rules');

        [$status] = $this->controller($store)->handle('POST', 'save', (string) json_encode(['rule' => ['sequence' => 2] + self::RULE]), self::JSON);
        self::assertSame(200, $status);
        self::assertCount(2, $store->practice()->all());
        self::assertSame(self::user(), $store->practice()->all()[1]['updated_by'], 'saved as the host\'s user');
        self::assertCount(1, $store->rules()->all());
    }

    #[Test]
    public function dataAndImportAreThePracticeDataSourcesOverThePracticeStore(): void
    {
        $store = $this->store();
        $store->practice()->save(self::RULE, self::user());
        $store->rules()->save(['type' => 'OTHER'] + self::RULE, self::user());

        self::assertSame([200, ['data' => null]], $this->controller($store)->handle('GET', 'data', ''));
        [$status, $body] = $this->controller($store)->handle('POST', 'import',
            (string) json_encode(['rules' => [['active' => 0, 'sequence' => 1] + self::RULE], 'data' => ['order' => ['number' => 'A-1']]]), self::JSON);

        self::assertSame(200, $status, (string) json_encode($body));
        self::assertSame(self::user(), $body['updated_by'], 'saved as the host\'s user');
        self::assertCount(2, $store->practice()->all(), 'a copy beside what was there, never replacing it');
        self::assertSame(self::RULE['type'] . '_COPY', $body['rules'][0]['type']);
        self::assertSame('{"order":{"number":"A-1"}}', json_encode($store->practiceData()->find(self::user())['data']));
        self::assertCount(1, $store->rules()->all(), 'the rules are never touched');

        self::assertSame(404, $this->controller($store)->handle('POST', 'start', '{}', self::JSON)[0], 'an action the practice routes do not have is the editor\'s, which has none such');
        [$status] = $this->controller($store)->handle('POST', 'data', '{"data":{"order":{"number":"B-2"}}}', self::JSON);
        self::assertSame(200, $status);
        self::assertSame('{"order":{"number":"B-2"}}', json_encode($store->practiceData()->find(self::user())['data']));
    }

    #[Test]
    public function anImportMergesAFieldNamedWithANumber(): void
    {
        $store = $this->store();
        $import = fn (string $data): array => $this->controller($store)->handle('POST', 'import',
            '{"rules":[' . json_encode(self::RULE) . '],"data":' . $data . '}', self::JSON);

        self::assertSame(200, $import('{"order":{"items":{"0":{"sku":"A"}}}}')[0]);
        [$status, $body] = $import('{"order":{"items":{"0":{"sku":"B","qty":2},"1":{"sku":"C"}}}}');

        self::assertSame(200, $status, (string) json_encode($body));
        self::assertSame(2, $body['added'], 'qty, and item 1');
        self::assertSame('{"order":{"items":{"0":{"sku":"A","qty":2},"1":{"sku":"C"}}}}', json_encode($store->practiceData()->find(self::user())['data']), 'what was held is kept');
    }

    #[Test]
    public function evaluateAnswersWhatThePhpEngineLoggedAtTheLevelsAskedAsTheHostsLoggerGotIt(): void
    {
        $store = $this->store();
        $store->practice()->save(self::RULE, self::user());
        $body = ['type' => 'LTC_PRACTICE', 'area' => 'PRACTICE_LANE', 'data_sources' => ['order' => ['number' => 'A-1001', 'total' => 750]]];

        [$status, $answer] = $this->evaluate($store, $body);
        self::assertSame(200, $status);
        self::assertFalse($answer['debug'], 'a host logger handed in directly is debug off');
        self::assertSame(['INFO'], array_column($answer['log'], 'level'), 'CRITICAL to INFO when none are asked: no DEBUG line with debug off');
        self::assertSame('Tap Rules evaluated.', $answer['log'][0]['message']);
        self::assertSame(['LTC_PRACTICE', 'PRACTICE_LANE'], [$answer['log'][0]['context']['type'], $answer['log'][0]['context']['area']]);
        [, $asked] = $this->evaluate($store, $body + ['log_levels' => ['CRITICAL', 'ERROR', 'WARN', 'INFO', 'DEBUG']]);
        self::assertSame(['INFO'], array_column($asked['log'], 'level'), 'DEBUG asked, none given while debug is off');

        $on = new PracticeController($store->practice(), $store->practiceData(), $this->access(), new DebugGate($this->logger, true));
        [, $whole] = $on->handle('POST', 'evaluate', (string) json_encode($body + ['log_levels' => ['DEBUG']]), self::JSON);
        self::assertTrue($whole['debug']);
        self::assertContains('Rule evaluated:', array_column($whole['log'], 'message'), 'debug on: what each rule read and decided');
        self::assertSame(['DEBUG'], array_values(array_unique(array_column($whole['log'], 'level'))), 'only the levels asked');
        self::assertSame($whole['data'], $answer['data'], 'the result is the same either way');

        foreach ([['FOCUS'], 'INFO', ['INFO', 'INFO']] as $levels) {
            self::assertSame([422, ['success' => false, 'data' => null, 'error' => 'log_levels is a list of levels, each once: CRITICAL, ERROR, WARN, INFO, DEBUG.', 'error_code' => 'VALIDATION_ERROR']],
                $this->evaluate($store, $body + ['log_levels' => $levels]), (string) json_encode($levels));
        }
    }

    /** @return iterable<string, array{string, ?string, int, string}> */
    public static function refusedEvaluations(): iterable
    {
        yield 'asked with GET' => ['GET', self::JSON, 405, 'method_not_allowed'];
        yield 'a POST not labelled JSON' => ['POST', 'text/plain', 415, 'not_json_request'];
        yield 'a POST with no label' => ['POST', null, 415, 'not_json_request'];
    }

    #[Test]
    #[DataProvider('refusedEvaluations')]
    public function anEvaluationAskedTheWrongWayIsRefusedNamingWhy(string $method, ?string $type, int $status, string $reason): void
    {
        [$got, $body] = $this->controller($this->store())->handle($method, 'evaluate', '{"type":"LTC_PRACTICE","area":"PRACTICE_LANE"}', $type);
        self::assertSame([$status, $reason], [$got, $body['reason']]);
    }

    #[Test]
    public function recordHitsKeepsRunItsBrowserRunInThePracticeStoresHits(): void
    {
        $store = $this->store();
        $hits = self::recorder();
        [$status, $body] = $this->controller($store, hits: $hits)->handle('POST', 'record_hits', $this->browserRun($store), self::JSON);

        self::assertSame([200, ['success' => true, 'data' => ['hits' => 1], 'error' => null, 'error_code' => null]], [$status, $body]);
        self::assertCount(1, $hits->runs);
        $run = $hits->runs[0];
        self::assertSame(['js', 'LTC_PRACTICE', 'PRACTICE_LANE', 1250, 40], [$run->port, $run->type, $run->area, $run->elapsedUs, $run->hits()[0]->elapsedUs]);
        self::assertSame((int) $store->practice()->all()[0]['id'], $run->hits()[0]->ruleId, 'the practice store\'s rule');
    }

    /** @return iterable<string, array{bool|null, string, string, int, string}> */
    public static function runsNotRecorded(): iterable
    {
        yield 'no recorder: hits are off' => [null, 'POST', 'run', 404, 'HITS_OFF'];
        yield 'a body that is not a run' => [false, 'POST', '{"type": "LTC_PRACTICE"}', 422, 'VALIDATION_ERROR'];
        yield 'a recorder that fails' => [true, 'POST', 'run', 503, 'HITS_UNAVAILABLE'];
    }

    #[Test]
    #[DataProvider('runsNotRecorded')]
    public function aRunNotRecordedIsSaidAndChangesNothing(?bool $fails, string $method, string $body, int $status, string $code): void
    {
        $store = $this->store();
        $run = $this->browserRun($store);
        $hits = $fails === null ? null : self::recorder($fails);
        [$got, $answer] = $this->controller($store, hits: $hits)->handle($method, 'record_hits', $body === 'run' ? $run : $body, self::JSON);
        self::assertSame([$status, $code], [$got, $answer['error_code']]);
        self::assertSame([], $hits === null ? [] : $hits->runs);
    }

    #[Test]
    public function recordHitsTakesJsonOnly(): void
    {
        $store = $this->store();
        $hits = self::recorder();
        [$status, $body] = $this->controller($store, hits: $hits)->handle('POST', 'record_hits', $this->browserRun($store), 'text/plain');
        self::assertSame([415, 'NOT_JSON'], [$status, $body['error_code']]);
        self::assertSame([], $hits->runs);
    }

    #[Test]
    public function recordHitsIsAnsweredToPostOnly(): void
    {
        $store = $this->store();
        $hits = self::recorder();
        [$status, $body] = $this->controller($store, hits: $hits)->handle('GET', 'record_hits', '', null);
        self::assertSame([405, ['error' => 'practice/record_hits is answered to POST only.', 'reason' => 'method_not_allowed']], [$status, $body]);
        self::assertSame([], $hits->runs);
    }

    #[Test]
    public function aJsonLabelWithACharsetIsJson(): void
    {
        [$status] = $this->controller($this->store())->handle('POST', 'evaluate', '{"type":"LTC_PRACTICE","area":"PRACTICE_LANE"}', 'Application/JSON; charset=utf-8');
        self::assertSame(200, $status);
    }

    #[Test]
    public function aBodyThatIsNotAnEvaluationIsTheControllersRefusal(): void
    {
        [$status, $body] = $this->controller($this->store())->handle('POST', 'evaluate', '[1, 2]', self::JSON);
        self::assertSame([422, 'VALIDATION_ERROR'], [$status, $body['error_code']]);
    }

    /** The Practice Lane's every route, evaluate included, asks for the practice section first. */
    #[Test]
    public function aUserTheAccessControlDoesNotLetPractiseIsNotAllowedOnAnyRoute(): void
    {
        $store = $this->store();
        $refusal = [403, ['error' => 'The user "' . self::userFor('demo') . '" may not use the practice section.', 'error_code' => 'NOT_ALLOWED']];
        foreach ([['GET', 'rules', ''], ['GET', 'data', ''], ['POST', 'evaluate', '{}'], ['POST', 'save', '{}'], ['POST', 'record_hits', '{}']] as [$method, $action, $body]) {
            self::assertSame($refusal, $this->controller($store, self::userFor('demo'), self::recorder())->handle($method, $action, $body, self::JSON), "$method $action");
        }
        self::assertSame(200, $this->controller($store, self::userFor('practice'))->handle('GET', 'rules', '')[0], 'the student practises');
        self::assertSame(200, $this->controller($store, self::userFor('rules'))->handle('GET', 'rules', '')[0], 'and the admin may too');
    }

    /** A host's logger handed in directly is debug off: a run's DEBUG lines (what each rule read) never reach it. */
    #[Test]
    public function aHostLoggerHandedInDirectlyGetsNoDebugLine(): void
    {
        $store = $this->store();
        $store->practice()->save(self::RULE, self::user());
        [$status] = $this->evaluate($store, ['type' => 'LTC_PRACTICE', 'area' => 'PRACTICE_LANE', 'data_sources' => ['order' => ['number' => 'A-1001', 'total' => 750]]]);

        self::assertSame(200, $status);
        self::assertSame([], array_filter($this->logger->records, static fn(array $r): bool => $r['level'] === 'debug'));
        self::assertStringNotContainsString('A-1001', (string) json_encode($this->logger->records), 'nor anything it read');
    }

    #[Test]
    public function anAccessControlThatThrowsIsAFailureAnsweredInWords(): void
    {
        $store = $this->store();
        $controller = new PracticeController($store->practice(), $store->practiceData(), $this->access(fn(): string => throw new RuntimeException('the directory at ldap://corp.internal is down')), $this->logger);

        foreach (['evaluate', 'data', 'rules'] as $action) {
            $this->logger->records = [];
            self::assertSame([500, ['error' => 'The practice request failed. The details are in the server log.']], $controller->handle('POST', $action, '{}', 'application/json'), $action);
            self::assertSame([['method' => 'POST', 'action' => $action, 'exception' => RuntimeException::class]], array_column($this->logger->records, 'context'),
                "$action: debug off, the cause its class alone");
        }
    }
}
