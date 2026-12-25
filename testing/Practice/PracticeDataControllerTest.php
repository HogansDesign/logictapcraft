<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Practice;

use DateTimeImmutable;
use LogicTapcraft\Access\AccessControlInterface;
use LogicTapcraft\Controllers\PracticeDataController;
use LogicTapcraft\Logging\DebugGate;
use LogicTapcraft\Repositories\PracticeDataRepositoryInterface;
use LogicTapcraft\Repositories\JsonFilePracticeDataRepository;
use LogicTapcraft\Repositories\JsonFileRuleRepository;
use LogicTapcraft\Testing\Support\RecordingLogger;
use LogicTapcraft\Testing\Support\InMemoryRuleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;

/**
 * LogicTapcraft\Controllers\PracticeDataController: the Practice Lane's data source (GET and POST data) and its
 * imports (POST import: rules as copies, their values added to the data source), over a practice store and its
 * data source in the test's own files.
 */
final class PracticeDataControllerTest extends PracticeTestCase
{
    private const string JSON = 'application/json';

    private JsonFileRuleRepository $rules;

    private JsonFilePracticeDataRepository $data;

    /**
     * What the ordinary requests log (a read, a save, a refusal): nothing at WARNING or above, checked after
     * every test. A test of a failure hands $this->logger in instead, and says what it logged.
     */
    private RecordingLogger $quiet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rules = new JsonFileRuleRepository($this->scratch() . '/practice.json');
        // A clock that moves one second at each save, so no test passes only because two saves fell in the same second.
        $seconds = 0;
        $this->data = new JsonFilePracticeDataRepository($this->scratch() . '/practice.data.json', $this->rules, static function () use (&$seconds): DateTimeImmutable {
            return new DateTimeImmutable('2026-11-25 20:00:00 UTC')->modify('+' . $seconds++ . ' seconds');
        });
        $this->quiet = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        try {
            $loud = array_filter($this->quiet->records, static fn(array $r): bool => in_array($r['level'], ['emergency', 'alert', 'critical', 'error', 'warning'], true));
            self::assertSame([], array_values(array_map(static fn(array $r): string => "{$r['level']} {$r['message']}", $loud)),
                'an ordinary request (a read, a save, a refusal) logs nothing at WARNING or above');
        } finally {
            parent::tearDown();
        }
    }

    private function controller(?string $user = null): PracticeDataController
    {
        return new PracticeDataController($this->rules, $this->data, $this->access($user), $this->quiet);
    }

    /** A rule as Rule Manager's Export writes one: a gate, and one check. */
    private static function exported(array $overrides = []): array
    {
        return $overrides + [
            'active' => 0, 'type' => 'STATUS', 'area' => 'APPROVED', 'sequence' => 4, 'target' => ['order.is_rush'], 'operator_name' => 'is_true', 'criteria' => null,
            'on_fail' => 'LOG', 'on_pass' => 'CONTINUE', 'reaction' => [], 'pass' => 'order.is_rush is yes: on to the checks.',
            'fail' => 'order.is_rush is not yes: the checks are skipped.', 'warn' => '', 'description' => "First, check that order.is_rush is yes.\nThen check that order.total is at most 500.",
            'sub_rule' => [['active' => 1, 'sequence' => '4.1', 'depends' => ['order.total'], 'operator_name' => 'num_<=', 'criteria' => [500],
                'on_fail' => 'RESTRICT', 'on_pass' => 'CONTINUE', 'pass' => 'order.total is at most 500.', 'fail' => 'Over 500: call O\'Hogan.', 'warn' => '', 'reaction' => []]],
        ];
    }

    /** A rule in editor form, saved straight into the practice store. */
    private function held(int $sequence, array $overrides = []): array
    {
        return $this->rules->save($overrides + ['sequence' => $sequence, 'target' => ['page.test'], 'operator_name' => 'is_true', 'sub_rule' => null] + self::exported(['type' => 'STATUS_COPY', 'area' => 'APPROVED_COPY']), 'before');
    }

    #[Test]
    public function withNothingSavedTheDataSourceIsNull(): void
    {
        self::assertSame([200, ['data' => null]], $this->controller()->handle('GET', 'data'));
    }

    #[Test]
    public function aDataSourceIsSavedAndReadBackWithItsObjectsKept(): void
    {
        [$status, $body] = $this->controller()->handle('POST', 'data', '{"data":{"order":{"total":5.0,"tags":{},"name":"O\'Hogan"}}}', self::JSON);
        self::assertSame(200, $status);
        self::assertSame(self::user(), $body['updated_by']);
        self::assertSame(self::user(), $body['student_email'], 'the data source is the user\'s own');

        [, $read] = $this->controller()->handle('GET', 'data');
        self::assertSame(['data', 'student_email', 'updated_by', 'updated_at', 'created_at'], array_keys($read));
        self::assertSame('{"order":{"total":5.0,"tags":{},"name":"O\'Hogan"}}', json_encode($read['data'], JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE));
        self::assertSame([], $this->rules->all(), 'saving data writes no rule');
    }

    #[Test]
    public function eachUserReadsAndSavesOnlyTheirOwnDataSource(): void
    {
        $student = self::userFor('practice');
        self::assertSame(200, $this->controller($student)->handle('POST', 'data', '{"data":{"order":{"total":1}}}', self::JSON)[0]);
        self::assertSame([200, ['data' => null]], $this->controller()->handle('GET', 'data'), 'another user has none of theirs');

        [$status, $body] = $this->controller()->handle('POST', 'import', json_encode(['rules' => [self::exported()], 'data' => ['order' => ['total' => 2]]]), self::JSON);
        self::assertSame(200, $status, json_encode($body));
        self::assertSame(self::user(), $body['student_email']);

        [, $theirs] = $this->controller($student)->handle('GET', 'data');
        self::assertSame([$student, $student, '{"order":{"total":1}}'], [$theirs['student_email'], $theirs['updated_by'], json_encode($theirs['data'])],
            'the student\'s data source untouched by another user\'s import');
        $file = json_decode((string) file_get_contents($this->scratch() . '/practice.data.json'), true);
        self::assertSame([[$student, []], [self::user(), [$body['rules'][0]['id']]]], array_map(static fn(array $r): array => [$r['student_email'], $r['rules']], $file['rows']),
            'one row each; the imported rule owned by the user who imported it');
    }

    #[Test]
    public function aDataSourceThatIsNotOneIsRefused(): void
    {
        foreach (['{"data":[]}', '{"data":{"order":1}}', '{}', '{"data":null}'] as $body) {
            [$status, $answer] = $this->controller()->handle('POST', 'data', $body, self::JSON);
            self::assertSame(422, $status, $body);
            self::assertArrayHasKey('error', $answer);
        }
        self::assertSame(400, $this->controller()->handle('POST', 'data', '[1]', self::JSON)[0]);
        self::assertNull($this->data->find(self::user()));
    }

    #[Test]
    public function importSavesEachRuleAsACopyAtTheEndOfItsSetNeverReplacingOneAndTheDataSourceOwnsThem(): void
    {
        $kept = $this->held(1, ['active' => 1]);
        $other = $this->held(1, ['area' => 'ELSEWHERE']);
        $rules = [self::exported(['id' => 99, 'sequence' => 7, 'updated_by' => 'someone', 'practice_data_id' => 5]), self::exported(['active' => 1, 'fail' => 'Second.']),
            self::exported(['type' => 'O\'Hogan "Q"', 'area' => 'café 🙂'])];

        [$status, $body] = $this->controller()->handle('POST', 'import', json_encode(['rules' => $rules, 'data' => ['order' => ['is_rush' => true, 'total' => 420]]]), self::JSON);

        self::assertSame(200, $status, json_encode($body));
        self::assertSame(['rules', 'added', 'data', 'student_email', 'updated_by', 'updated_at', 'created_at'], array_keys($body));
        $copies = array_map(static fn(array $r): array => [$r['type'], $r['area'], $r['sequence'], $r['active'], $r['fail']], $body['rules']);
        self::assertSame([
            ['STATUS_COPY', 'APPROVED_COPY', 2, 0, 'order.is_rush is not yes: the checks are skipped.'],
            ['STATUS_COPY', 'APPROVED_COPY', 3, 1, 'Second.'],
            ['O\'Hogan "Q"_COPY', 'café 🙂_COPY', 1, 0, 'order.is_rush is not yes: the checks are skipped.'],
        ], $copies, 'each a copy, at the end of its set, in the order given, switched as it came');
        self::assertNotSame(99, $body['rules'][0]['id'], 'never the id it came with');
        self::assertIdentical(array_map(fn(array $r): ?array => $this->rules->find((int) $r['id']), $body['rules']), $body['rules'], 'each rule answered as the store holds it');
        self::assertSame(self::user(), $body['rules'][0]['updated_by']);
        self::assertSame('2.1', (string) $body['rules'][0]['sub_rule'][0]->sequence, 'its sub-rules named under it');
        self::assertIdentical($kept, $this->rules->find($kept['id']), 'the rule already there kept as it was');
        self::assertIdentical($other, $this->rules->find($other['id']));
        self::assertCount(5, $this->rules->all());
        self::assertSame(2, $body['added']);
        self::assertSame(['is_rush' => true, 'total' => 420], (array) $body['data']->order);
        $file = json_decode((string) file_get_contents($this->scratch() . '/practice.data.json'), true);
        self::assertSame(array_column($body['rules'], 'id'), $file['rows'][0]['rules'], 'the data source owns the copies');
    }

    #[Test]
    public function anImportAsksTheAccessControlOnceHoweverManyRulesItSaves(): void
    {
        $access = new class ($this->access()) implements AccessControlInterface {
            public int $asked = 0;

            public function __construct(private readonly AccessControlInterface $inner)
            {
            }

            public function user(): string
            {
                return $this->inner->user();
            }

            public function allows(string $user, string $section): bool
            {
                $this->asked++;
                return $this->inner->allows($user, $section);
            }
        };
        $controller = new PracticeDataController($this->rules, $this->data, $access, $this->quiet);
        $rules = [self::exported(), self::exported(['fail' => 'Second.']), self::exported(['fail' => 'Third.'])];

        [$status, $body] = $controller->handle('POST', 'import', json_encode(['rules' => $rules, 'data' => ['order' => ['is_rush' => true]]]), self::JSON);

        self::assertSame(200, $status, json_encode($body));
        self::assertCount(3, $body['rules']);
        self::assertSame(1, $access->asked, 'the import asks the host once, for the request, never once more for each rule it saves');
    }

    #[Test]
    public function importAddsOnlyTheValuesTheDataSourceLacksEveryValueThereKept(): void
    {
        $this->data->save(json_decode('{"request":{"days":3,"note":null},"old":{"v":1}}'), self::user());
        $given = ['request' => ['days' => 0, 'note' => 'x', 'start' => '2026-11-23'], 'policy' => ['max_days' => 0, 'limits' => ['low' => 1, 'high' => 2]]];

        [$status, $body] = $this->controller()->handle('POST', 'import', json_encode(['rules' => [self::exported()], 'data' => $given]), self::JSON);

        self::assertSame(200, $status, json_encode($body));
        self::assertSame('{"request":{"days":3,"note":null,"start":"2026-11-23"},"old":{"v":1},"policy":{"max_days":0,"limits":{"low":1,"high":2}}}',
            json_encode($this->data->find(self::user())['data']), 'held values kept, null and records too; new ones added, deeper too');
        self::assertSame(4, $body['added'], 'start, max_days, low and high');
    }

    #[Test]
    public function aRefusedRuleOrDataChangesNothing(): void
    {
        $kept = $this->held(1);
        $this->data->save(json_decode('{"old":{"v":1}}'), self::user());

        [$status, $body] = $this->controller()->handle('POST', 'import', json_encode(['rules' => [self::exported(), self::exported(['fail' => ''])], 'data' => ['order' => ['total' => 1]]]), self::JSON);
        self::assertSame(422, $status);
        self::assertArrayHasKey('fail', $body['errors']);
        self::assertSame(1, $body['index'], 'the rule refused, by its place in the list');

        [$status] = $this->controller()->handle('POST', 'import', json_encode(['rules' => [self::exported()], 'data' => ['order' => 5]]), self::JSON);
        self::assertSame(422, $status, 'data that is no data source is refused before a rule is saved');

        self::assertSame([$kept['id']], array_column($this->rules->all(), 'id'), 'the first rule taken back out; the store\'s rule kept');
        self::assertSame('{"old":{"v":1}}', json_encode($this->data->find(self::user())['data']), 'and its data source');
    }

    /** The practice data source, failing at the step named ('save' or 'attachRule'), as a store that is down would. */
    private function dataFailingAt(string $step): PracticeDataRepositoryInterface
    {
        return new class($this->data, $step) implements PracticeDataRepositoryInterface {
            public function __construct(private readonly PracticeDataRepositoryInterface $data, private readonly string $step)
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
                $this->step === 'attachRule' ? throw new RuntimeException('the data store is down') : $this->data->attachRule($student, $ruleId);
            }
        };
    }

    /** @return iterable<string, array{string}> */
    public static function stepsThatFail(): iterable
    {
        yield 'the data source not saved' => ['save'];
        yield 'the rules not attached' => ['attachRule'];
    }

    #[Test]
    #[DataProvider('stepsThatFail')]
    public function aDataSourceThatCannotBeSavedLeavesTheStoreAsItWas(string $step): void
    {
        $this->held(1);
        $this->held(2, ['area' => 'ELSEWHERE', 'sequence' => 1]);
        $this->data->save((object) ['order' => (object) ['total' => 3]], self::user());
        $rulesBefore = $this->rules->all();
        $dataBefore = $this->data->find(self::user());

        $controller = new PracticeDataController($this->rules, $this->dataFailingAt($step), $this->access(), $this->logger);
        [$status] = $controller->handle('POST', 'import', json_encode(['rules' => [self::exported(), self::exported()], 'data' => ['order' => ['total' => 9]]]), self::JSON);

        self::assertSame(500, $status);
        self::assertIdentical($rulesBefore, $this->rules->all(), 'every earlier rule kept, the new ones taken back out');
        // Put back by saving it again, so updated_at is the time of that save; everything else is as it was.
        $dataAfter = $this->data->find(self::user());
        unset($dataBefore['updated_at'], $dataAfter['updated_at']);
        self::assertIdentical($dataBefore, $dataAfter, 'the data source as it was');
        self::assertSame(['LogicTapcraft practice data request failed'], $this->logger->messages('error'), 'the failure answered, and logged once');
    }

    /** A first import that fails part way leaves none of its values: the data source made for it is left empty, as no store deletes one. */
    #[Test]
    public function aFirstImportThatFailsLeavesNoneOfItsValues(): void
    {
        $controller = new PracticeDataController($this->rules, $this->dataFailingAt('attachRule'), $this->access(), $this->logger);
        [$status] = $controller->handle('POST', 'import', json_encode(['rules' => [self::exported()], 'data' => ['order' => ['total' => 9]]]), self::JSON);

        self::assertSame(500, $status);
        self::assertSame([], $this->rules->all(), 'no rule');
        self::assertSame('{}', json_encode($this->data->find(self::user())['data'] ?? null), 'and no value');
    }

    #[Test]
    public function aRuleThatCannotBeTakenBackIsLoggedBesideTheFailureAnswered(): void
    {
        $rules = new class extends InMemoryRuleRepository {
            public function delete(int $id, string $updatedBy, ?\Closure $refuse = null): ?array
            {
                throw new RuntimeException('the rule store is down too');
            }
        };
        $controller = new PracticeDataController($rules, $this->dataFailingAt('save'), $this->access(), new DebugGate($this->logger, true));
        [$status] = $controller->handle('POST', 'import', json_encode(['rules' => [self::exported()], 'data' => ['order' => ['total' => 9]]]), self::JSON);

        self::assertSame(500, $status);
        $errors = array_values(array_filter($this->logger->records, static fn(array $r): bool => $r['level'] === 'error'));
        self::assertSame(['LogicTapcraft practice could not put its rules back.', 'LogicTapcraft practice data request failed'], array_column($errors, 'message'));
        self::assertSame('the rule store is down too', $errors[0]['context']['exception']->getMessage());
        self::assertSame('the data store is down', $errors[1]['context']['exception']->getMessage(), 'the failure answered is the one that led there');
    }

    #[Test]
    public function aRuleStoreThatFailsMidImportTakesBackTheRulesItSaved(): void
    {
        $rules = new class extends InMemoryRuleRepository {
            public int $places = 0;

            public function place(array $rule, string $updatedBy, bool $makeRoom): array
            {
                return ++$this->places === 2 ? throw new RuntimeException('the rule store is down') : parent::place($rule, $updatedBy, $makeRoom);
            }
        };
        $data = new JsonFilePracticeDataRepository($this->scratch() . '/practice.data.json', $rules);
        $rules->save(['sequence' => 1, 'target' => ['page.test'], 'operator_name' => 'is_true', 'sub_rule' => null] + self::exported(['type' => 'STATUS_COPY', 'area' => 'APPROVED_COPY']), 'before');
        $data->save((object) ['order' => (object) ['total' => 3]], self::user());
        $rulesBefore = $rules->all();
        $dataBefore = $data->find(self::user());

        $controller = new PracticeDataController($rules, $data, $this->access(), $this->logger);
        [$status] = $controller->handle('POST', 'import', json_encode(['rules' => [self::exported(), self::exported(['fail' => 'Second.']), self::exported(['fail' => 'Third.'])],
            'data' => ['order' => ['total' => 9]]]), self::JSON);

        self::assertSame(500, $status);
        self::assertSame(2, $rules->places, 'the import stopped at the rule the store failed on');
        self::assertIdentical($rulesBefore, $rules->all(), 'the rule saved before the failure taken back out, the earlier rule kept');
        self::assertIdentical($dataBefore, $data->find(self::user()), 'the data source as it was');
        self::assertSame(['LogicTapcraft practice data request failed'], $this->logger->messages('error'), 'the failure answered, and logged once');
    }

    #[Test]
    public function eachRuleAfterTheFirstIsAskedForThePlacePastTheOneTheStoreGaveTheRuleBefore(): void
    {
        // Another author reaches the set while the import is in it: the first copy's place is taken, and the store
        // sends it to the end.
        $rival = ['sequence' => 1, 'target' => ['page.test'], 'operator_name' => 'is_true', 'sub_rule' => null] + self::exported(['type' => 'STATUS_COPY', 'area' => 'APPROVED_COPY']);
        $rules = new class ($rival) extends InMemoryRuleRepository {
            /** @var list<int> */
            public array $asked = [];

            public function __construct(private readonly array $rival)
            {
            }

            public function place(array $rule, string $updatedBy, bool $makeRoom): array
            {
                $this->asked[] = (int) $rule['sequence'];
                if (count($this->asked) === 1) {
                    $this->save($this->rival, 'someone else');
                }
                return parent::place($rule, $updatedBy, $makeRoom);
            }
        };
        $controller = new PracticeDataController($rules, new JsonFilePracticeDataRepository($this->scratch() . '/practice.data.json', $rules), $this->access(), $this->quiet);

        [$status, $body] = $controller->handle('POST', 'import', json_encode(['rules' => [self::exported(), self::exported(['fail' => 'Second.'])], 'data' => ['order' => ['total' => 9]]]), self::JSON);

        self::assertSame(200, $status, json_encode($body));
        self::assertSame([2, 3], array_column($body['rules'], 'sequence'), 'each copy at the end of its set');
        self::assertSame([1, 3], $rules->asked, 'the second copy asked for the place past where the store put the first, never past where the first asked');
    }

    /** A user no store can keep as a data source's student is refused before anything is read or written, never a database error. */
    #[Test]
    public function aUserNoStoreCanKeepIsRefusedBeforeAnythingIsWritten(): void
    {
        $long = str_repeat('a', 256);
        $everyone = new class ($long) implements AccessControlInterface {
            public function __construct(private readonly string $user)
            {
            }

            public function user(): string
            {
                return $this->user;
            }

            public function allows(string $user, string $section): bool
            {
                return true;
            }
        };
        $controller = new PracticeDataController($this->rules, $this->data, $everyone, $this->quiet);
        foreach ([['GET', 'data', ''], ['POST', 'data', '{"data":{"o":{"v":1}}}'], ['POST', 'import', json_encode(['rules' => [self::exported()], 'data' => ['o' => ['v' => 1]]])]] as [$method, $action, $body]) {
            self::assertSame([403, ['error' => 'The host supplied a user of 256 characters; at most 255 are kept (updated_by).', 'error_code' => 'USER_TOO_LONG']],
                $controller->handle($method, $action, $body, self::JSON), "$method $action");
        }
        self::assertSame([], $this->rules->all(), 'no rule written');
        self::assertFileDoesNotExist($this->scratch() . '/practice.data.json');
    }

    /** A user the access control lets in, in bytes no store keeps as text, is refused as a student before anything is read. */
    #[Test]
    public function aUserThatIsNotUtf8TextIsRefusedAsAStudent(): void
    {
        $everyone = new class implements AccessControlInterface {
            public function user(): string
            {
                return "student\xC3(";
            }

            public function allows(string $user, string $section): bool
            {
                return true;
            }
        };
        $controller = new PracticeDataController($this->rules, $this->data, $everyone, $this->quiet);
        foreach ([['GET', 'data', ''], ['POST', 'data', '{"data":{"o":{"v":1}}}']] as [$method, $action, $body]) {
            self::assertSame([403, ['error' => 'A data source belongs to a student: the student is not UTF-8 text.']],
                $controller->handle($method, $action, $body, self::JSON), "$method $action");
        }
        self::assertFileDoesNotExist($this->scratch() . '/practice.data.json');
    }

    #[Test]
    public function importNeedsRulesAndAUser(): void
    {
        self::assertSame([400, ['error' => 'The request body is not a JSON object.']], $this->controller()->handle('POST', 'import', '[1]', self::JSON));
        foreach (['{"data":{}}', '{"rules":[],"data":{}}', '{"rules":[1],"data":{}}', '{"rules":{"a":{}},"data":{}}', '{"rules":[{}, "x"],"data":{}}'] as $body) {
            self::assertSame([400, ['error' => 'Send {"rules": [{...}], "data": {...}}: one rule or more, each a JSON object.']],
                $this->controller()->handle('POST', 'import', $body, self::JSON), $body);
        }
        self::assertSame(403, $this->controller(' ')->handle('POST', 'import', json_encode(['rules' => [self::exported()], 'data' => ['o' => ['v' => 1]]]), self::JSON)[0]);
        self::assertSame(403, $this->controller(' ')->handle('POST', 'data', '{"data":{}}', self::JSON)[0]);
        self::assertSame([], $this->rules->all());
    }

    #[Test]
    public function aPostMustBeJsonAndAnUnknownActionIs404(): void
    {
        foreach ([null, 'text/plain', 'application/x-www-form-urlencoded'] as $type) {
            self::assertSame(415, $this->controller()->handle('POST', 'data', '{"data":{}}', $type)[0], (string) $type);
            self::assertSame(415, $this->controller()->handle('POST', 'import', '{}', $type)[0], (string) $type);
        }
        self::assertSame(200, $this->controller()->handle('POST', 'data', '{"data":{}}', 'Application/JSON; charset=utf-8')[0]);
        self::assertSame(404, $this->controller()->handle('GET', 'import')[0]);
        self::assertSame(404, $this->controller()->handle('DELETE', 'data')[0]);
        self::assertSame(404, $this->controller()->handle('GET', 'rules')[0], 'the editor\'s actions are the editor\'s');
    }

    #[Test]
    public function aUserTheAccessControlDoesNotLetPractiseIsNotAllowed(): void
    {
        $refusal = [403, ['error' => 'The user "' . self::userFor('demo') . '" may not use the practice section.', 'error_code' => 'NOT_ALLOWED']];
        self::assertSame($refusal, $this->controller(self::userFor('demo'))->handle('GET', 'data'));
        self::assertSame($refusal, $this->controller(self::userFor('demo'))->handle('POST', 'data', '{"data":{}}', self::JSON));
        self::assertSame(200, $this->controller(self::userFor('practice'))->handle('GET', 'data')[0], 'the student practises');
    }

    /** A failure is a 500 with fixed text; a host's logger handed in directly is debug off: the cause its class alone, never in the answer. */
    #[Test]
    public function aFailureIsA500AndAHostLoggerHandedInDirectlyGetsTheClassAlone(): void
    {
        $failing = new class implements PracticeDataRepositoryInterface {
            public function find(string $student): ?array
            {
                throw new RuntimeException('SQLSTATE at /srv/secret');
            }

            public function save(stdClass $data, string $student): array
            {
                throw new RuntimeException('SQLSTATE at /srv/secret');
            }

            public function attachRule(string $student, int $ruleId): void
            {
                throw new RuntimeException('SQLSTATE at /srv/secret');
            }
        };
        $controller = fn(LoggerInterface $logger) => new PracticeDataController($this->rules, $failing, $this->access(), $logger);

        self::assertSame([500, ['error' => 'The practice request failed. The details are in the server log.']], $controller($this->logger)->handle('GET', 'data'));
        self::assertSame([['method' => 'GET', 'action' => 'data', 'user' => self::user(), 'exception' => RuntimeException::class]], array_column($this->logger->records, 'context'));

        $this->logger->records = [];
        [$status, $body] = $controller(new DebugGate($this->logger, true))->handle('GET', 'data');
        self::assertSame([500, 'SQLSTATE at /srv/secret'], [$status, $body['detail']], 'debug on: the cause may travel');
        self::assertSame('SQLSTATE at /srv/secret', $this->logger->records[0]['context']['exception']->getMessage(), 'and the log has it whole');
    }

    #[Test]
    public function anAccessControlThatThrowsIsAFailureAnsweredInWords(): void
    {
        $controller = new PracticeDataController($this->rules, $this->data, $this->access(fn(): string => throw new RuntimeException('the directory at ldap://corp.internal is down')), $this->logger);

        self::assertSame([500, ['error' => 'The practice request failed. The details are in the server log.']], $controller->handle('GET', 'data'));
        self::assertSame([['method' => 'GET', 'action' => 'data', 'user' => null, 'exception' => RuntimeException::class]], array_column($this->logger->records, 'context'));
    }
}
