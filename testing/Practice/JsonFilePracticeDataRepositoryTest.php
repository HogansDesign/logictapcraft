<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Practice;

use DateTimeImmutable;
use DateTimeZone;
use LogicTapcraft\Repositories\JsonFilePracticeDataRepository;
use LogicTapcraft\Testing\Support\InMemoryRuleRepository;
use PHPUnit\Framework\Attributes\Test;
use stdClass;

/** LogicTapcraft\Repositories\JsonFilePracticeDataRepository: the Practice Lane's data source as one JSON file. */
final class JsonFilePracticeDataRepositoryTest extends PracticeTestCase
{
    private int $tick = 0;

    /** The practice store's rules the data source may own: ids 3, 5 and 9. */
    private static function practiceRules(): InMemoryRuleRepository
    {
        $rules = new InMemoryRuleRepository();
        foreach ([3, 5, 9] as $id) {
            $rules->rules[$id] = ['id' => $id, 'type' => 'LTC_PRACTICE', 'area' => 'PRACTICE_LANE', 'sequence' => $id];
        }
        return $rules;
    }

    private function store(?string $file = null, ?InMemoryRuleRepository $rules = null): JsonFilePracticeDataRepository
    {
        return new JsonFilePracticeDataRepository($file ?? $this->scratch() . '/practice.data.json', $rules ?? self::practiceRules(),
            fn(): DateTimeImmutable => new DateTimeImmutable('2026-11-25 20:00:00', new DateTimeZone('UTC'))->modify('+' . $this->tick++ . ' seconds'));
    }

    private static function data(string $json): stdClass
    {
        return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function itLivesBesideThePracticeRules(): void
    {
        self::assertSame('/srv/rules/logictapcraft-practice.data.json', JsonFilePracticeDataRepository::besideRules('/srv/rules/logictapcraft-practice.json'));
        self::assertSame('/srv/practice.data.json', JsonFilePracticeDataRepository::besideRules('/srv/practice'));
    }

    #[Test]
    public function nothingIsSavedUntilTheFirstSave(): void
    {
        self::assertNull($this->store()->find(self::user()));
        self::assertFileDoesNotExist($this->scratch() . '/practice.data.json');
    }

    #[Test]
    public function aSaveIsReadBackExactlyAndALaterOneKeepsItsCreation(): void
    {
        $store = $this->store();
        $first = $store->save(self::data('{"order":{"total":5.0,"tags":{},"name":"O\'Hogan \"Q\" \\\\ café 🙂\nline"}}'), self::user());
        $again = $this->store()->find(self::user());
        self::assertSame(['id' => 1, 'student_email' => self::user(), 'updated_by' => self::user(), 'updated_at' => '2026-11-25 20:00:00', 'created_at' => '2026-11-25 20:00:00'],
            array_diff_key($first, ['data' => 1]));
        self::assertSame(['id', 'student_email', 'data', 'updated_by', 'updated_at', 'created_at'], array_keys($again));
        self::assertSame(json_encode($first['data'], JSON_PRESERVE_ZERO_FRACTION), json_encode($again['data'], JSON_PRESERVE_ZERO_FRACTION), 'as saved, 5.0 and {} included');
        self::assertIdentical(new stdClass(), $again['data']->order->tags);
        $second = $store->save(self::data('{"cart":{"sum":1}}'), self::user());
        self::assertSame([1, '2026-11-25 20:00:01', '2026-11-25 20:00:00'], [$second['id'], $second['updated_at'], $second['created_at']]);
        self::assertSame('{"cart":{"sum":1}}', json_encode($this->store()->find(self::user())['data']), 'its data replaced');
    }

    #[Test]
    public function eachStudentHasARowOfTheirOwn(): void
    {
        $store = $this->store();
        $store->save(self::data('{"a":{"v":1}}'), self::user());
        self::assertNull($store->find(self::otherUser()), 'another student has none');
        $theirs = $store->save(self::data('{"b":{"v":2}}'), self::otherUser());
        self::assertSame([2, self::otherUser(), self::otherUser()], [$theirs['id'], $theirs['student_email'], $theirs['updated_by']]);
        $store->save(self::data('{"a":{"v":3}}'), self::user());
        $store->attachRule(self::otherUser(), 9);
        self::assertSame(['{"a":{"v":3}}', '{"b":{"v":2}}'], [json_encode($store->find(self::user())['data']), json_encode($store->find(self::otherUser())['data'])]);
        $rows = json_decode((string) file_get_contents($this->scratch() . '/practice.data.json'), true)['rows'];
        self::assertSame([[1, self::user(), []], [2, self::otherUser(), [9]]], array_map(static fn(array $r): array => [$r['id'], $r['student_email'], $r['rules']], $rows));
    }

    /** One data source owns a rule: attaching it to another student's takes it from the first, as the table's one column does. */
    #[Test]
    public function aRuleAttachedToAnotherStudentsDataSourceIsTakenFromTheFirst(): void
    {
        $file = $this->scratch() . '/practice.data.json';
        $store = $this->store($file);
        $store->save(self::data('{}'), self::user());
        $store->save(self::data('{}'), self::otherUser());
        $store->attachRule(self::user(), 3);
        $store->attachRule(self::user(), 5);

        $store->attachRule(self::otherUser(), 3);

        $owned = array_map(static fn(array $r): array => $r['rules'], json_decode((string) file_get_contents($file), true)['rows']);
        self::assertSame([[5], [3]], $owned, 'rule 3 is the other student\'s alone; rule 5 stays');
    }

    /** A rule deleted from the practice store since it was attached leaves the list at the student's next save or attachRule(). */
    #[Test]
    public function aDeletedRuleLeavesTheListAtTheNextWrite(): void
    {
        $file = $this->scratch() . '/practice.data.json';
        $rules = self::practiceRules();
        $store = $this->store($file, $rules);
        $store->save(self::data('{}'), self::user());
        foreach ([3, 5, 9] as $id) {
            $store->attachRule(self::user(), $id);
        }
        $owned = static fn(): array => json_decode((string) file_get_contents($file), true)['rows'][0]['rules'];

        unset($rules->rules[5]);
        $store->save(self::data('{"o":{}}'), self::user());
        self::assertSame([3, 9], $owned(), 'a save drops it');

        unset($rules->rules[3]);
        $store->attachRule(self::user(), 9);
        self::assertSame([9], $owned(), 'and so does an attachRule()');
    }

    #[Test]
    public function aWriteReadsTheRuleStoreOnceHoweverManyRulesTheDataSourceOwns(): void
    {
        $rules = new class extends InMemoryRuleRepository {
            public int $reads = 0;

            public function find(int $id): ?array
            {
                $this->reads++;
                return parent::find($id);
            }

            public function all(): array
            {
                $this->reads++;
                return parent::all();
            }
        };
        foreach (range(1, 40) as $id) {
            $rules->rules[$id] = ['id' => $id, 'type' => 'LTC_PRACTICE', 'area' => 'PRACTICE_LANE', 'sequence' => $id];
        }
        $store = $this->store(rules: $rules);
        $store->save(self::data('{}'), self::user());
        foreach (range(1, 39) as $id) {
            $store->attachRule(self::user(), $id);
        }

        $rules->reads = 0;
        $store->attachRule(self::user(), 40);
        self::assertSame(2, $rules->reads, 'the rule attached looked up, then the store read once for every rule already owned, never once per rule');
        $rules->reads = 0;
        $store->save(self::data('{"o":{}}'), self::user());
        self::assertSame(1, $rules->reads, 'a save reads the store once too');
        self::assertSame(range(1, 40), json_decode((string) file_get_contents($this->scratch() . '/practice.data.json'), true)['rows'][0]['rules']);
    }

    #[Test]
    public function attachRuleRecordsEachRuleOnce(): void
    {
        $file = $this->scratch() . '/practice.data.json';
        self::assertSame('No data source is saved: save one before a rule is attached to it', self::refusal(fn() => $this->store()->attachRule(self::user(), 3)));
        $store = $this->store();
        $store->save(self::data('{}'), self::user());
        $store->attachRule(self::user(), 3);
        $store->attachRule(self::user(), 3);
        $store->attachRule(self::user(), 5);
        $store->save(self::data('{"o":{}}'), self::user());
        self::assertSame([3, 5], json_decode((string) file_get_contents($file), true)['rows'][0]['rules'], 'kept across a later save');
        $before = (string) file_get_contents($file);
        self::assertSame('Rule 4 is not in the practice store: only a rule the store holds is attached to a data source.', self::refusal(fn() => $store->attachRule(self::user(), 4)),
            'a rule the store does not hold: never a quiet no-op');
        self::assertSame($before, (string) file_get_contents($file), 'and nothing written');
    }

    #[Test]
    public function whatIsNotADataSourceIsRefusedAndNothingWritten(): void
    {
        self::assertSame('Source order is not a record: a record is an object of fields, {"total": 420}.',
            self::refusal(fn() => $this->store()->save(self::data('{"order":[1]}'), self::user())));
        foreach ([fn() => $this->store()->find(''), fn() => $this->store()->save(self::data('{}'), ' '), fn() => $this->store()->attachRule("\t", 1)] as $call) {
            self::assertSame('A data source belongs to a student: the student is blank.', self::refusal($call));
        }
        self::assertFileDoesNotExist($this->scratch() . '/practice.data.json');
    }

    #[Test]
    public function aFileThatIsNotADataSourceStoreIsRefusedNamingIt(): void
    {
        $row = fn(array $over = []): string => (string) json_encode($over + ['id' => 1, 'student_email' => self::user(), 'data' => new stdClass(), 'rules' => [], 'updated_by' => self::user(), 'updated_at' => 'b', 'created_at' => 'c']);
        foreach (['{' => 'The practice data source is not JSON: ',
            '[]' => ' is not a practice data source store: expected {"rows": [...]}',
            '{"row":{}}' => ' is not a practice data source store: expected {"rows": [...]}',
            '{"rows":{"a":1}}' => ' is not a practice data source store: expected {"rows": [...]}',
            '{"rows":[1]}' => ': row 1 is not an object',
            '{"rows":[' . $row(['id' => 0]) . ']}' => ': row 1 has no id of its own',
            '{"rows":[' . $row() . ',' . $row(['student_email' => self::otherUser()]) . ']}' => ': row 2 has no id of its own',
            '{"rows":[' . $row(['data' => []]) . ']}' => ': row 1: A data source is a JSON object of records',
            '{"rows":[' . $row(['rules' => ['1']]) . ']}' => ': row 1: rules is not a list of rule ids',
            '{"rows":[' . $row(['updated_by' => 1]) . ']}' => ': row 1: updated_by is not text',
            '{"rows":[' . $row(['student_email' => null]) . ']}' => ': row 1: student_email is not text',
            '{"rows":[' . $row(['student_email' => ' ']) . ']}' => ': row 1: A data source belongs to a student: the student is blank.',
            '{"rows":[' . $row() . ',' . $row(['id' => 2]) . ']}' => ': row 2: its student has a data source already'] as $text => $why) {
            $file = $this->scratch('broken.json', $text);
            self::assertStringContainsString($why, (string) self::refusal(fn() => $this->store($file)->find(self::user())), $text);
        }
    }

    #[Test]
    public function itsFolderMustExist(): void
    {
        self::assertSame("The practice data source's folder does not exist: /no/such", self::refusal(fn() => new JsonFilePracticeDataRepository('/no/such/p.json', self::practiceRules())));
        self::assertSame('The practice data source is a folder, not a file: ' . $this->scratch(), self::refusal(fn() => new JsonFilePracticeDataRepository($this->scratch(), self::practiceRules())));
    }
}
