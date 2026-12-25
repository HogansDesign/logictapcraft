<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Practice;

use DateTimeImmutable;
use LogicTapcraft\Controllers\PracticeSandboxController;
use LogicTapcraft\DataSources\MemoryCache;
use LogicTapcraft\DataSources\TapcraftSourceInterface;
use LogicTapcraft\Exceptions\DataSourceException;
use LogicTapcraft\Repositories\JsonFilePracticeDataRepository;
use LogicTapcraft\Repositories\JsonFileRuleRepository;
use LogicTapcraft\Repositories\PracticeData;
use LogicTapcraft\Repositories\PracticeDataRepositoryInterface;
use LogicTapcraft\Services\DataSourceService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use stdClass;

/**
 * LogicTapcraft\Controllers\PracticeSandboxController: the Practice Lane's fence. A sandbox holds a Tapcraft Source's worked
 * rules on a fresh read of it, or the demo's, kept in the host's cache for one student's tab, never in the practice store;
 * the student changes its data and runs it; Transfer a copy upserts it into their own. Over a practice store, its data
 * source, a rules folder and a cache of the test's own.
 */
final class PracticeSandboxControllerTest extends PracticeTestCase
{
    private const string JSON = 'application/json';
    private const string TAB = 'tab0123456789abcdef';

    private JsonFileRuleRepository $rules;
    private JsonFilePracticeDataRepository $data;
    private MemoryCache $cache;
    private ?int $kg = 10;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rules = new JsonFileRuleRepository($this->scratch() . '/practice.json');
        $this->data = new JsonFilePracticeDataRepository($this->scratch() . '/practice.data.json', $this->rules,
            static fn(): DateTimeImmutable => new DateTimeImmutable('2026-12-20 12:00:00 UTC'));
        $this->cache = new MemoryCache();
    }

    /** A rules folder of one set, CRATE · LOAD, two rules: a crate goes on the truck under its weight limit, and with a label. */
    private function folder(): string
    {
        $rule = static fn(int $sequence, string $target, string $operator, mixed $criteria): array => ['active' => 0, 'type' => 'CRATE', 'area' => 'LOAD',
            'sequence' => $sequence, 'target' => [$target], 'operator_name' => $operator, 'criteria' => $criteria, 'sub_rule' => null, 'on_fail' => 'RESTRICT',
            'on_pass' => 'CONTINUE', 'reaction' => null, 'pass' => "Rule $sequence passed.", 'fail' => "Rule $sequence failed.", 'warn' => '', 'description' => ''];
        $this->scratch('worked/rules/LOAD-01-limit/rule_definition.json', (string) json_encode($rule(1, 'crate.kg', 'num_<=', ['{{ limits.kg }}'])));
        $this->scratch('worked/rules/LOAD-02-label/rule_definition.json', (string) json_encode($rule(2, 'crate.label', 'exists', null)));
        $this->scratch('worked/rules/cases/CRATE/LOAD.json', (string) json_encode(['today' => '2026-12-20', 'cases' => [['name' => 'light', 'data_sources' => ['crate' => ['kg' => 5, 'label' => 'A'], 'limits' => ['kg' => 10]],
            'expect' => ['success' => true, 'conclusion_by' => null, 'passed' => [true, true], 'dropped' => [], 'reactions' => []]]]]));
        return $this->scratch() . '/worked/rules';
    }

    /** A source of a crate's limits that is a Tapcraft Source; $this->kg is what it answers now, null that it can't answer. */
    private function depot(): TapcraftSourceInterface
    {
        $now = fn(): ?int => $this->kg;
        return new class ($now, $this->folder()) implements TapcraftSourceInterface {
            public function __construct(private readonly \Closure $now, private readonly string $folder)
            {
            }

            public function getName(): string
            {
                return 'limits';
            }

            public function fetch(array $criteria = []): array
            {
                $kg = ($this->now)();
                return $kg === null ? throw DataSourceException::fetchFailed('limits', new RuntimeException('the depot did not answer')) : ['kg' => $kg];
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
                return ['crate' => ['kg' => $answer['kg'] - 2, 'label' => 'Spare parts']];
            }
        };
    }

    private function controller(?string $user = null, bool $cache = true, ?PracticeDataRepositoryInterface $data = null): PracticeSandboxController
    {
        $sources = new DataSourceService($this->logger);
        $sources->register($this->depot());
        return new PracticeSandboxController($this->rules, $data ?? $this->data, $this->access($user), $this->logger, $sources, $cache ? $this->cache : null);
    }

    /**
     * The practice data store, recording each rule attached as [student, id] in $attached, and throwing at $step
     * ('save' or 'attachRule') when one is named.
     *
     * @param list<array{string, int}> $attached
     */
    private function dataSeen(array &$attached, ?string $step = null): PracticeDataRepositoryInterface
    {
        return new class ($this->data, $attached, $step) implements PracticeDataRepositoryInterface {
            /** @param list<array{string, int}> $attached */
            public function __construct(private readonly PracticeDataRepositoryInterface $data, private array &$attached, private readonly ?string $step)
            {
            }

            public function find(string $student): ?array
            {
                return $this->data->find($student);
            }

            public function save(stdClass $data, string $student): array
            {
                return $this->step === 'save' ? throw new RuntimeException('the data store is down') : $this->data->save($data, $student);
            }

            public function attachRule(string $student, int $ruleId): void
            {
                if ($this->step === 'attachRule') {
                    throw new RuntimeException('the data store is down');
                }
                $this->attached[] = [$student, $ruleId];
                $this->data->attachRule($student, $ruleId);
            }
        };
    }

    /**
     * Opens the demo's sandbox on the rules and data given.
     *
     * @param list<array<string, mixed>> $rules
     * @param array<string, mixed> $data
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function demo(array $rules, array $data = ['request' => ['days' => 3]]): array
    {
        return $this->controller()->handle('POST', 'sandbox', (string) json_encode(['key' => self::TAB, 'choice' => 'demo', 'label' => 'Acme-Demo',
            'rules' => $rules, 'data' => $data]), self::JSON);
    }

    /** @return array<string, mixed> a demo rule: the request's days at most $most */
    private static function demoRule(int $sequence, int $most = 5, string $type = 'LTC_DEMO_FORM_LOAD'): array
    {
        return ['active' => 1, 'type' => $type, 'area' => 'TIME_OFF_REQUEST', 'sequence' => $sequence, 'target' => ['request.days'], 'operator_name' => 'num_<=',
            'criteria' => [$most], 'sub_rule' => null, 'on_fail' => 'RESTRICT', 'on_pass' => 'CONTINUE', 'reaction' => null, 'pass' => 'Within it.', 'fail' => 'Too many.', 'warn' => '', 'description' => ''];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function transferDemo(?PracticeDataRepositoryInterface $data = null, ?string $user = null): array
    {
        return $this->controller($user, data: $data)->handle('POST', 'sandbox_transfer', (string) json_encode(['key' => self::TAB, 'choice' => 'demo']), self::JSON);
    }

    /** @param array<string, mixed> $more */
    private function ask(string $action, array $more = [], ?string $user = null): array
    {
        return $this->controller($user)->handle('POST', $action, (string) json_encode($more + ['key' => self::TAB, 'choice' => 'limits']), self::JSON);
    }

    #[Test]
    public function aSandboxIsTheWorkedRulesOnAFreshReadKeptInTheCacheAndNeverInThePracticeStore(): void
    {
        [$status, $body] = $this->ask('sandbox');

        self::assertSame(200, $status);
        self::assertSame(['limits', 'Depot', ['CRATE · LOAD']], [$body['choice'], $body['label'], $body['sets']]);
        self::assertSame([1, 2], array_map(static fn(object $r): int => (int) $r->sequence, $body['rules']), 'the worked rules, as they run once live');
        self::assertSame([1, 2], array_map(static fn(object $r): int => $r->id, $body['rules']), 'each numbered, so both engines name it alike');
        self::assertSame(['limits' => ['kg' => 10], 'crate' => ['kg' => 8, 'label' => 'Spare parts']], json_decode((string) json_encode($body['data']), true), 'the source\'s answer, and the sample made from it');
        self::assertSame([], $this->rules->all(), 'nothing in the practice store');
        self::assertNull($this->data->find(self::user()), 'nothing in the student\'s data source');
        self::assertTrue($this->cache->has(PracticeSandboxController::cacheKey(self::user(), self::TAB, 'limits')), 'kept in the cache, by student, tab and choice');
    }

    #[Test]
    public function itsDataIsReadAndSavedAndAFreshOpenBringsItBackAsTheSourceSaysNow(): void
    {
        $this->ask('sandbox');
        [$status, $body] = $this->ask('sandbox_data', ['data' => ['limits' => ['kg' => 10], 'crate' => ['kg' => 12, 'label' => 'Heavy']]]);
        self::assertSame(200, $status);
        self::assertSame(12, $this->ask('sandbox_data')[1]['data']->crate->kg, 'the student\'s change, kept for the tab');

        $this->kg = 20;
        self::assertSame(['kg' => 20], (array) $this->ask('sandbox')[1]['data']->limits, 'Reset sandbox: a fresh read');
        self::assertSame(18, $this->ask('sandbox_data')[1]['data']->crate->kg, 'every change gone');
        self::assertSame(422, $this->ask('sandbox_data', ['data' => [1, 2]])[0], 'data that is not a data source is refused');
    }

    #[Test]
    public function itRunsItsOwnRulesReadOnlyOnTheDataItIsGiven(): void
    {
        $this->ask('sandbox');
        $run = fn(int $kg, string $label): array => $this->ask('sandbox_evaluate', ['type' => 'CRATE', 'area' => 'LOAD',
            'data_sources' => ['limits' => ['kg' => 10], 'crate' => ['kg' => $kg, 'label' => $label]]])[1];

        self::assertTrue($run(8, 'A')['data']['success']);
        self::assertSame([false, 1], [$run(12, 'A')['data']['success'], $run(12, 'A')['data']['conclusion_by']], 'over the limit');
        self::assertSame(2, $run(8, '')['data']['conclusion_by'], 'with no label');
        self::assertArrayHasKey('log', $run(8, 'A'), 'Run it shows what the PHP engine logged');
    }

    #[Test]
    public function transferACopyUpsertsTheRulesAndTheDataIntoTheStudentsOwnNeverTwice(): void
    {
        $this->ask('sandbox');
        $this->ask('sandbox_data', ['data' => ['limits' => ['kg' => 10], 'crate' => ['kg' => 9, 'label' => 'Mine']]]);
        $this->data->save((object) ['crate' => (object) ['kg' => 1, 'color' => 'red'], 'own' => (object) ['n' => 1]], self::user());

        [$status, $body] = $this->ask('sandbox_transfer');
        self::assertSame(200, $status, (string) json_encode($body));
        self::assertSame([2, 0, 'Depot'], [count($body['rules']), $body['replaced'], $body['source']]);
        self::assertSame(['CRATE_COPY'], array_values(array_unique(array_column($this->rules->all(), 'type'))));
        $held = json_decode((string) json_encode($this->data->find(self::user())['data']), true);
        self::assertSame(['kg' => 9, 'color' => 'red', 'label' => 'Mine'], $held['crate'], 'the sandbox\'s values replace theirs, field by field');
        self::assertSame(['n' => 1], $held['own'], 'every other value of theirs kept');

        $again = $this->ask('sandbox_transfer')[1];
        self::assertSame([2, 2], [count($again['rules']), $again['replaced']], 'a second transfer replaces the copies, rule for rule');
        self::assertCount(2, $this->rules->all(), 'never a duplicate');
        self::assertSame(array_column($body['rules'], 'id'), array_column($again['rules'], 'id'), 'the same rules, updated in place');
    }

    #[Test]
    public function transferACopyAttachesEveryRuleToTheStudentsDataSource(): void
    {
        $this->ask('sandbox');
        $attached = [];
        [$status, $body] = $this->controller(data: $this->dataSeen($attached))->handle('POST', 'sandbox_transfer', (string) json_encode(['key' => self::TAB, 'choice' => 'limits']), self::JSON);

        self::assertSame(200, $status, (string) json_encode($body));
        self::assertSame(array_map(static fn(array $r): array => [self::user(), $r['id']], $body['rules']), $attached, 'each rule saved, attached to the student\'s own');
    }

    /** @return iterable<string, array{string}> */
    public static function stepsThatFail(): iterable
    {
        yield 'the data source not saved' => ['save'];
        yield 'the rules not attached' => ['attachRule'];
    }

    #[Test]
    #[DataProvider('stepsThatFail')]
    public function aTransferThatFailsPutsEveryRuleAndTheDataBackAsTheyWere(string $step): void
    {
        $this->demo([self::demoRule(1), self::demoRule(2, 9)]);
        self::assertSame(200, $this->transferDemo()[0]);
        // The student changes their copy of rule 1 in Personal, and keeps a value of their own.
        $mine = $this->rules->all()[0];
        $this->rules->save(['pass' => 'Mine now.'] + $mine, self::user());
        $this->demo([self::demoRule(1), self::demoRule(2, 9), self::demoRule(3, 12)], ['request' => ['days' => 8]]);
        $this->data->save((object) ['request' => (object) ['days' => 1], 'own' => (object) ['n' => 1]], self::user());
        $rulesBefore = $this->rules->all();
        $dataBefore = $this->data->find(self::user());

        $attached = [];
        [$status] = $this->transferDemo($this->dataSeen($attached, $step));

        self::assertSame(500, $status);
        $plain = static fn(array $rules): array => array_map(static fn(array $r): array => array_diff_key($r, ['updated_at' => 0, 'updated_by' => 0]), $rules);
        self::assertSame($plain($rulesBefore), $plain($this->rules->all()), 'the copy replaced saved again as it was, the one added taken back out');
        self::assertSame('Mine now.', $this->rules->all()[0]['pass']);
        $dataAfter = $this->data->find(self::user());
        unset($dataBefore['updated_at'], $dataAfter['updated_at']);
        self::assertSame(json_encode($dataBefore), json_encode($dataAfter), 'the data source as it was');
        self::assertSame(['LogicTapcraft practice sandbox request failed'], $this->logger->messages('error'), 'the failure answered, and logged once');
    }

    #[Test]
    public function aRuleRefusedPartWayTransfersNothing(): void
    {
        // 60 characters is a type; with _COPY it is 65, one past what a type may be.
        $this->demo([self::demoRule(1), self::demoRule(1, 5, str_repeat('T', 60))]);
        $this->data->save((object) ['own' => (object) ['n' => 1]], self::user());
        $dataBefore = json_encode($this->data->find(self::user()));

        [$status, $body] = $this->transferDemo();

        self::assertSame([422, 1], [$status, $body['index']], (string) json_encode($body));
        self::assertArrayHasKey('type', $body['errors']);
        self::assertSame([], $this->rules->all(), 'the rule saved before it taken back out');
        self::assertSame($dataBefore, json_encode($this->data->find(self::user())), 'the data source untouched');
    }

    #[Test]
    public function dataTheStudentsOwnCouldNotHoldIsRefusedBeforeAnyRuleIsSaved(): void
    {
        $this->demo([self::demoRule(1)], ['request' => ['days' => 3], 'note' => ['text' => str_repeat('n', 2000)]]);
        $this->data->save((object) ['own' => (object) ['text' => str_repeat('o', PracticeData::MAX_BYTES - 1000)]], self::user());

        [$status, $body] = $this->transferDemo();

        self::assertSame([422, 'The data source is larger than ' . PracticeData::MAX_BYTES . ' bytes as JSON.'], [$status, $body['error']]);
        self::assertSame([], $this->rules->all(), 'nothing saved');
    }

    #[Test]
    public function aSetNumberedWithGapsLandsOnItsPlacesAndIsReplacedThereEveryTime(): void
    {
        $this->demo([self::demoRule(10), self::demoRule(20, 9)]);

        $first = $this->transferDemo()[1];
        $again = $this->transferDemo()[1];

        self::assertSame([[1, 2], 0], [array_column($first['rules'], 'sequence'), $first['replaced']]);
        self::assertSame([2, array_column($first['rules'], 'id')], [$again['replaced'], array_column($again['rules'], 'id')], 'the same two, replaced');
        self::assertCount(2, $this->rules->all(), 'never a duplicate');
    }

    #[Test]
    public function aCopyAnotherStudentTransferredBecomesTheTransferringStudentsOwn(): void
    {
        $other = self::otherUser();
        $this->data->save(new stdClass(), $other);
        $this->controller($other)->handle('POST', 'sandbox', (string) json_encode(['key' => self::TAB, 'choice' => 'demo', 'rules' => [self::demoRule(1)], 'data' => new stdClass()]), self::JSON);
        $theirs = $this->transferDemo(user: $other)[1]['rules'][0]['id'];

        $this->demo([self::demoRule(1, 9)]);
        $attached = [];
        $mine = $this->transferDemo($this->dataSeen($attached))[1];

        self::assertSame([1, $theirs], [$mine['replaced'], $mine['rules'][0]['id']], 'the practice store\'s rules are shared: the copy at its place replaced');
        self::assertSame([[self::user(), $theirs]], $attached, 'and attached to this student, taken from the other (one owner)');
    }

    #[Test]
    public function aSandboxIsItsTabsOwnAndGoneWhenItsKeyIs(): void
    {
        $this->ask('sandbox');
        $otherTab = $this->controller()->handle('POST', 'sandbox_data', (string) json_encode(['key' => 'tab9999999999999999', 'choice' => 'limits']), self::JSON);
        self::assertSame([404, 'no_sandbox_open'], [$otherTab[0], $otherTab[1]['reason']], 'another tab has none');
        self::assertSame('This sandbox is gone: pick its worked rules again for a fresh one.', $otherTab[1]['error']);
        self::assertSame(404, $this->ask('sandbox_data', [], self::userFor('rules'))[0], 'another student has none');
        self::assertSame(404, $this->ask('sandbox_transfer', [], self::userFor('rules'))[0]);
    }

    #[Test]
    public function aSourceThatCantAnswerOpensNoSandbox(): void
    {
        $this->kg = null;
        [$status, $body] = $this->ask('sandbox');

        self::assertSame([503, 'fetch_failed', 'limits', 'Depot'], [$status, $body['reason'], $body['source'], $body['provider']], 'the source named');
        self::assertSame('The data source "limits" could not be read; the cause is in the server log. No sandbox was opened.', $body['error']);
        self::assertSame(['A Tapcraft Source could not be read for the Practice Lane.'], $this->logger->messages('error'), 'and the cause is in the log');
        self::assertFalse($this->cache->has(PracticeSandboxController::cacheKey(self::user(), self::TAB, 'limits')));
    }

    #[Test]
    public function theDemosSandboxHoldsTheRulesAndDataTheLaneSendsEachRuleChecked(): void
    {
        $rule = ['active' => 1, 'type' => 'LTC_DEMO_FORM_LOAD', 'area' => 'TIME_OFF_REQUEST', 'sequence' => 1, 'target' => ['request.days'], 'operator_name' => 'num_<=',
            'criteria' => [5], 'sub_rule' => null, 'on_fail' => 'RESTRICT', 'on_pass' => 'CONTINUE', 'reaction' => null, 'pass' => 'Within it.', 'fail' => 'Too many.', 'warn' => '', 'description' => ''];
        $open = fn(array $rules): array => $this->controller()->handle('POST', 'sandbox', (string) json_encode(['key' => self::TAB, 'choice' => 'demo', 'label' => 'Acme-Demo',
            'rules' => $rules, 'data' => ['request' => ['days' => 3]]]), self::JSON);

        [$status, $body] = $open([$rule]);
        self::assertSame(200, $status, (string) json_encode($body));
        self::assertSame(['Acme-Demo', ['LTC_DEMO_FORM_LOAD · TIME_OFF_REQUEST']], [$body['label'], $body['sets']]);
        self::assertSame(422, $open([array_merge($rule, ['on_fail' => 'NEVER'])])[0], 'a rule out of form is refused');
        self::assertSame(400, $open([])[0], 'no rules: nothing to play with');
    }

    #[Test]
    public function withNoCacheThereIsNoSandboxAndEveryRequestIsHeldToItsForm(): void
    {
        $none = $this->controller(cache: false)->handle('POST', 'sandbox', (string) json_encode(['key' => self::TAB, 'choice' => 'limits']), self::JSON);
        self::assertSame([404, 'no_sandbox'], [$none[0], $none[1]['reason']]);

        $controller = $this->controller();
        self::assertSame(400, $controller->handle('POST', 'sandbox', '{"key": "short", "choice": "limits"}', self::JSON)[0], 'a key is a tab\'s random value');
        self::assertSame(400, $controller->handle('POST', 'sandbox', '{"key": "' . self::TAB . '"}', self::JSON)[0], 'no choice');
        self::assertSame(415, $controller->handle('POST', 'sandbox', '{}', 'text/plain')[0]);
        self::assertSame(405, $controller->handle('GET', 'sandbox')[0]);
        self::assertSame([404, 'unknown_source'], (static fn(array $a): array => [$a[0], $a[1]['reason']])($this->ask('sandbox', ['choice' => 'weather'])));
        self::assertSame(403, $this->ask('sandbox', [], self::userFor('demo'))[0], 'a user the lane does not let in');
    }
}
