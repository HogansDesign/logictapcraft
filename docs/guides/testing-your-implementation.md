<!-- audience: adopter · depth: guide -->
<!-- summary: The adopter kit: your data sources, rule store, wiring, backend and rules held to what the engine reads -->
# Testing Your Implementation

_Last updated: 2026-12-24 16:09:55 CST_

The package ships checks you run on your own code, in your own PHPUnit suite: the **adopter kit**, in
its `testing/` folder (`LogicTapcraft\Testing\`), which holds everything test-related and which nothing else
in the package uses. Extend its test cases in your own suite. The kit's worked examples, the package's
own `FileDataSource`, `JsonFileRuleRepository` and a host wired from its own pieces held to it, run where
they are installed, with the demo's and the Practice Lane's own tests:
`vendor/bin/phpunit -c vendor/hogansdesign/logictapcraft/testing/phpunit.xml.dist`. Copy them to start. **Every piece a check needs is required, and every check runs: nothing skips.** A capability
only some sources or stores have (checking the caller, taking the Rule Editor's updates) is a test case
of its own, which you extend only when yours has it. The shipped run is green only when every test
passes: `testing/phpunit.xml.dist` fails it on a deprecation, a notice, a warning, a risky, skipped or
incomplete test, and a test that prints; give your own suite its attributes for the same strictness.

**Logic Tapcraft needs PHP alone; every tool these checks use is yours to add, or not.**

| You have | You can run |
|---|---|
| PHP | The headless demo, `vendor/bin/logictapcraft-demo`: proof the package works where you installed it; and your rules' cases, `vendor/bin/logictapcraft-cases rules/` ([cases](testing-rules.md#cases-your-scenarios-run-end-to-end)) |
| PHP and PHPUnit (`composer require --dev phpunit/phpunit`) | Every check below, in your own suite; and the shipped tests, in place: `testing/phpunit.xml.dist`'s suites `logictapcraft` (the kit's worked examples), `demo` and `practice`; run one with `--testsuite` |
| Node and jsdom (`npm install --save-dev jsdom`) | `checkCases()`, `checkBackend()`, and the demo's and the Practice Lane's own JS tests: `node --test vendor/hogansdesign/logictapcraft/testing/js/` |

The checks are tested with PHPUnit 13.4, and with jsdom 31 on Node 26. An older PHPUnit may not know a setting `testing/phpunit.xml.dist` uses.

| Check | Holds your… | Extend |
|---|---|---|
| [Your data sources](#your-data-sources) | `DataSourceInterface` sources to the contract the engine reads them by | `DataSourceContractTestCase`; for a Tapcraft Source, `TapcraftSourceContractTestCase` beside it; for a source that checks its caller, `CallerTrustContractTestCase`; for one that answers from the Shelf, `ShelvedSourceContractTestCase` |
| [Your rule store](#your-rule-store) | rule store to keeping a rule exactly as Tapcraft reads it | `RuleStoreContractTestCase`; for one the Rule Editor writes to, `RuleRepositoryContractTestCase` |
| [Your rule history](#your-rule-history) | rule store that keeps each rule's history to keeping it as the shipped stores do | `RuleHistoryContractTestCase` |
| [Your rule hits](#your-rule-hits) | recorder of rule hits, and the report it answers, to recording each run and reading it back as the shipped one does | `RuleHitsContractTestCase` |
| [Your write conflicts](#your-write-conflicts) | rule store that many servers write to, to telling a conflict (safe to try again) from any other failure | `RuleWriteConflictContractTestCase` |
| [Your backend](#your-backend-javascript) | backend, through your transport, to what the JS engine reads: data sources and Tap Rules | `checkBackend()` (JavaScript) |
| [Your wiring](#your-wiring) | config, evaluation endpoint and access control, as your host builds them | `WiringContractTestCase` |
| [Your rules](testing-rules.md#cases-your-scenarios-run-end-to-end) | Tap Rules to the cases you wrote for them, end to end, against their recorded results | `RuleCasesTestCase`; in JavaScript, `checkCases()` |

## The demo's and the Practice Lane's own tests

The demo and the Practice Lane ship with their tests: proof they work where you installed them, and
worked tests to start your own from. The demo's run on its own files and its own day, 2026-11-15,
whatever today is; the lane's on stores and pages of their own, never yours.

| Tests | Where | Run |
|---|---|---|
| The headless demo, its file server, its data source (PHP) | the package's `testing/Demo/` (`LogicTapcraft\Testing\Demo\`, over `DemoTestCase`) | `vendor/bin/phpunit -c vendor/hogansdesign/logictapcraft/testing/phpunit.xml.dist --testsuite demo` |
| The demo and its page module on a page (JavaScript, jsdom) | the package's `testing/js/demo/` (`testing/js/support.js`: a recording logger and `until()`) | `node --test vendor/hogansdesign/logictapcraft/testing/js/` |
| The Practice Lane's controllers, its data source and their stores (PHP) | the package's `testing/Practice/` (`LogicTapcraft\Testing\Practice\`, over `PracticeTestCase`: users and access of its own) | `vendor/bin/phpunit -c vendor/hogansdesign/logictapcraft/testing/phpunit.xml.dist --testsuite practice` |
| The Practice Lane's steps, its blanks, its data source and a run, then the lane mounted (JavaScript, jsdom) | the package's `testing/js/practice/`, on `testing/js/editor-page.js` (the editor's page: jsdom, a stub server) | `node --test vendor/hogansdesign/logictapcraft/testing/js/` |

Both PHP bases share `LogicTapcraft\Testing\Support\`: `TestHelpers` (a scratch folder, the refusal a piece of code
throws, a strict comparison), `RecordingLogger` (a PSR-3 logger that keeps its lines) and
`InMemoryRuleRepository` (a rule store in memory). Use them in your own tests.

## Your data sources

Extend `DataSourceContractTestCase` once per data source, saying how your host builds it and which
requests to ask it, every one:

```php
use LogicTapcraft\DataSources\DataSourceInterface;
use LogicTapcraft\Testing\DataSourceContractTestCase;

final class PolicySourceTest extends DataSourceContractTestCase
{
    protected function source(): DataSourceInterface
    {
        return new PolicySource($connection);   // as your host builds it
    }

    protected function answeredCriteria(): array
    {
        return ['office' => 'harbor'];
    }

    protected function otherAnsweredCriteria(): array
    {
        return ['office' => 'lakeside'];
    }

    protected function noRecordCriteria(): array
    {
        return ['office' => 'nowhere'];
    }

    protected function refusedCriteria(): array
    {
        return ['office' => '../harbor'];
    }
}
```

| You give | | It checks |
|---|---|---|
| `source()` | required | Its name can lead a rule's path: not empty, no dot, no space at either end. `getCacheTTL()` is zero or more |
| `answeredCriteria()`: a request with a record | required | `validate()` accepts it; `DataSourceService::load()` answers it as JSON, holding the record; the cache key is the same each time it is asked |
| `otherAnsweredCriteria()`: another record | required | Its cache key differs, and so does its answer, by what it holds: the same record twice fails, however nested |
| `noRecordCriteria()`: a well-formed request with no record | required | `validate()` accepts it; `fetch()` throws `DataSourceException` with the reason `no_record`, and nothing of another kind |
| `refusedCriteria()`: a request `validate()` refuses | required | `validate()` answers a list of plain sentences, never an empty one |

**A source that checks its caller** extends `CallerTrustContractTestCase` instead: every check above,
and one more, for which it gives `untrustedSource()` too, the source built for a caller it does not
trust. `validate()` must throw `DataSourceException` with the reason `not_authorized` for that caller's
`answeredCriteria()`. `DataSourceService::load()` runs `validate()` on every request, before the cache,
so that is where a source establishes trust. A source that trusts every caller (a `FileDataSource`)
extends `DataSourceContractTestCase` alone.

**A source that answers from the Shelf** ([a source on someone else's
service](../reference/data-sources.md#a-source-on-someone-elses-service)) extends `ShelvedSourceContractTestCase`
instead. It gives the same four requests, and in place of `source()` the two pieces, which the kit refreshes first:

| You give | | It checks |
|---|---|---|
| `shelvedSource($shelf)` | required | `keys()` is a list of texts, at least one, each once. With nothing on the Shelf, `fetch()` is `fetch_failed`, never `no_record`. `getCacheTTL()` is `0` |
| `feed()`: its feed, over an answer you recorded, so no test calls the provider | required | It answers JSON for every key |

The worked examples: `FileDataSourceContractTest`, the package's own `FileDataSource`;
`OfficeClosureSourceContractTest`, `Examples\OfficeClosureSource`, which answers from the Shelf; and
`OfficeScopedSourceContractTest`, `Examples\OfficeScopedSource` over it, a source built for each request
with the offices its caller may see, refusing any other as `not_authorized`.

**A Tapcraft Source** (`TapcraftSourceInterface`: its worked rules, offered in the Practice Lane) extends
`TapcraftSourceContractTestCase` as well, beside its data source check. It gives one piece, `tapcraftSource()`: the source built as
your host builds it, ready to answer its `sampleKey()` (a shelved one refreshed first, on an answer you recorded).

| It checks | |
|---|---|
| `provider()` | names who publishes it, on one line |
| `workedRules()` | is a whole rules folder: each rule a folder, its cases and their recorded results there, a set at least |
| `sampleKey()` | is a request the source accepts (`validate()` finds nothing wrong with it) |
| `sample()` | names each further data source as a rule's path starts, each a JSON object or list; on the source's answer and the sample together, every worked rule can be checked: none drops out for want of data, and every path a rule reads is there (its target, each sub-rule's `depends`, each `{{ reference }}`; one read by `exists` aside), a sub-rule behind a gate that did not pass on the sample included. `sample([])` is still data, never an error |

## Your rule store

Extend `RuleRepositoryContractTestCase` once per rule store the Rule Editor writes to (a
`RuleRepositoryInterface`), giving the store **empty**, as your host builds it for a test (a fresh test
table, a truncated one, a new file): each check writes its rules in through `save()`, then reads them
back.

```php
use LogicTapcraft\Repositories\RuleRepositoryInterface;
use LogicTapcraft\Testing\RuleRepositoryContractTestCase;

final class RuleStoreTest extends RuleRepositoryContractTestCase
{
    protected function store(): RuleRepositoryInterface
    {
        return new MyRuleStore($this->freshTestConnection());   // empty, as your host builds it
    }
}
```

A store rules are only read from (a `RuleSourceInterface` your own loader fills) extends
`RuleStoreContractTestCase`, giving its `store()` and `write()`, writing the rows as your host writes
rules: every check below but those marked `RuleRepositoryContractTestCase` only, which ask for what it has no
means to do.

Its rules are the package's `public/testing/rule-store-check.json` (served at `/logictapcraft/testing/`): twelve rows in stored form, type
`KIT`, area `STORE`, each the text or shape a store must keep exactly.

| Rule | Holds |
|---|---|
| 1 | An apostrophe and double quotes (`O'Hogan`, `"as typed"`), in the criteria, the messages and the tags, with a backslash among the tags |
| 2 | Backslashes, in a pattern and a message |
| 3 | Accents, as set members, in the messages and in the tags, with an emoji tag |
| 4 | Emoji, four bytes each in UTF-8 |
| 5 | Newlines, a tab and a line separator in the messages and the description |
| 6 | Two data paths, and criteria mixing a number with a data reference |
| 7 | Sub-rules, one switched off |
| 8, 9 | Reactions: a list of two (a call among them), and one stored as a bare object |
| 10 | A message at its full length, 255 characters, and a description at its full length, 2,000, accents and emoji among them |
| 11 | Criteria at its full length, 65,535 bytes as stored (a set of 8,191 codes), and a sub-rule's the same: a criteria column must hold 64 KB, and the sub-rules more |
| 12 | A switched-off rule |

| Check | It checks |
|---|---|
| `everyRuleReadsBackAsWritten` | Every rule reads back once, none lost and none extra, and equals its row as written, field by field and type by type, as `Rule::fromArray()` reads both |
| `aTapsRulesAreItsSwitchedOnRules` | `tapRules('KIT', 'STORE')` answers every switched-on rule of the set, and no rule of another. A switched-off rule among them, or another order, passes: the engine drops the one and sorts the other |
| `aTapsRulesAreMatchedExactly` | (type, area) is matched byte for byte: `kit`, `store`, `KIT `, `STORE `, `KÍT` and `STÖRE` match nothing. A case- or accent-insensitive comparison, a database's default collation among them, fails it |
| `aTapsRulesComeInOrderNoneSwitchedOff` | `RuleRepositoryContractTestCase` only: `tapRules('KIT', 'STORE')` answers the switched-on rules in sequence order, and no other |
| `anUpdateChangesTheRuleInPlace` | `RuleRepositoryContractTestCase` only: saving a rule again by its id changes it in place, no second row, its new text exact and every other field as it was |
| `aDeleteClosesUpItsSetAllAtOnce` | `RuleRepositoryContractTestCase` only: `delete()` removes the rule and numbers its set 1 … n again, every rule after it one place down in its order, its sub-rules renamed with it (7.1 under rule 7 is 6.1); it answers each rule moved, and `null` for a rule that is not there |
| `aDeleteAsksItsCheckOfTheRuleAsStoredAndARefusalWritesNothing` | `RuleRepositoryContractTestCase` only: `delete($id, $updatedBy, $refuse)` asks `$refuse` once, with the rule as your store holds it; what it throws, `delete()` throws as it came (never wrapped), writing nothing; when it returns, the delete goes on; for a rule that is not there it is not asked. Ask it inside the unit that deletes, once nothing else can change the rule (in a database: after the row is read `FOR UPDATE`): the Rule Editor's checks (switched off, not in a reserved set) are made there |
| `aSaveThatWouldLeaveAGapIsRefusedWritingNothing` | `RuleRepositoryContractTestCase` only: `save()` refuses a new rule past the end of its set, a rule it would move (moving is `place()`'s), and sub-rules 1.1, 1.3; each refusal, an `InvalidArgumentException` in your store's words, writes nothing |
| `aFullSetRefusesAnotherRuleWritingNothing` | `RuleRepositoryContractTestCase` only: a set takes 999 rules through `save()`, and `save()` refuses a 1000th, writing nothing: a tap has at most 999 (`Rule::MOST_RULES`) |
| `aRuleIsFoundByItsId` | `RuleRepositoryContractTestCase` only: `find()` answers each rule `all()` lists, that very rule, and `null` for an id no rule has |
| `theStoreCountsItsRulesAndKnowsEachSetsEnd` | `RuleRepositoryContractTestCase` only: `counts()` is `['rules' => 0, 'active' => 0]` for the empty store and `['rules' => 12, 'active' => 11]` once the kit's rules are written (whole numbers, in that order); `highestSequence('KIT', 'STORE')` is `0`, then `12`, the switched-off last rule counted, and another area's is its own (`0`) |
| `aTakenPlaceIsKnown` | `RuleRepositoryContractTestCase` only: `sequenceTaken()` says a used place is taken, the place after the last is free, a rule's own place is free to it, and another area's places are its own |
| `placeMovesARuleAndItsSetStaysWhole` | `RuleRepositoryContractTestCase` only: `place()` with `makeRoom` puts the rule where it is typed, the rules it passed one place along, and answers each of them moved; without it, a taken place sends the rule to the end (`taken`), and one past the end is the end (`past_end`); sub-rules with a gap are refused, an `InvalidArgumentException`, moving nothing |

**A refusal is an `InvalidArgumentException`**: that is what the Rule Editor answers `422` for. Anything
else your store throws is a failure, and the kit lets it through as an error naming it, never as a refusal.

They are `KIT` rules, for a test store only: never load them beside production rules. The worked
example, `JsonFileRuleStoreContractTest`, holds the package's own `JsonFileRuleRepository` to
`RuleRepositoryContractTestCase`.

## Your rule history

A store that keeps each rule's history (`RuleHistoryInterface`: the shipped `RuleRepository` and
`JsonFileRuleRepository` both do) extends `RuleHistoryContractTestCase` too, giving the store **empty**:

```php
use LogicTapcraft\Repositories\RuleHistoryInterface;
use LogicTapcraft\Repositories\RuleRepositoryInterface;
use LogicTapcraft\Testing\RuleHistoryContractTestCase;

final class RuleHistoryTest extends RuleHistoryContractTestCase
{
    protected function store(): RuleRepositoryInterface&RuleHistoryInterface
    {
        return new MyRuleStore($this->freshTestConnection());   // empty, as your host builds it
    }
}
```

Each check writes rules of one set, `HISTORY_CHECK · ONE_SET`, each with a sub-rule:

| Check | It checks |
|---|---|
| `aNewRulesHistoryIsItsOriginAlone` | A rule just saved has one entry, its origin: the rule as saved |
| `anEditAddsOneRevisionTheRuleAsItNowStands` | An edit adds exactly one revision, however many steps the store takes to place it; the origin is untouched, and the newest entry is the rule as it stands |
| `aSaveThatChangesNothingAddsNothing` | The same rule saved again, by another user, adds nothing: who changed it and when are not a change |
| `aNumberRewrittenAsAnotherTypeIsARevision` | A sub-rule's `500` saved as `500.0` is a revision: a store compares versions with every type kept |
| `aMoveAddsOneRevisionToEachRuleItMoves` | Moving a rule adds one revision to it, at its new place (never a place it was parked at on the way), and one to each rule it moved along, sub-rules renamed with them; a rule left where it was has none |
| `aDeleteTakesTheRulesHistoryWithIt` | A deleted rule has no history, and the rule its set closed up gets one revision at its new place |
| `aRuleKeepsItsOriginAndItsLastRevisions` | After `RuleHistoryInterface::MOST_REVISIONS` (50) edits and ten more, the origin is still there, unchanged, followed by the 50 newest revisions, oldest first |
| `aRuleTheStoreDoesNotHoldHasNoHistory` | `history()` of an id no rule has is `[]` |

The worked example, `JsonFileRuleHistoryContractTest`, holds `JsonFileRuleRepository` to it. On MySQL, the
history is the schema file's triggers' (your rule store's database needs the schema file as this version ships
it, [the history table](../reference/rule-schema.md#history-logictapcraft_rule_history)).

## Your rule hits

A recorder of your own ([rule hits](rule-hits.md): `RuleHitsInterface`, with the report it answers,
`RuleHitsReportInterface`) extends `RuleHitsContractTestCase`, giving your rule store **empty**, your recorder over
it holding **no run** and keeping **90 days**, and a way to make the runs older:

```php
use LogicTapcraft\Hits\RuleHitsInterface;
use LogicTapcraft\Hits\RuleHitsReportInterface;
use LogicTapcraft\Repositories\RuleRepositoryInterface;
use LogicTapcraft\Testing\RuleHitsContractTestCase;

final class RuleHitsTest extends RuleHitsContractTestCase
{
    protected function store(): RuleRepositoryInterface
    {
        return new MyRuleStore($this->freshTestConnection());   // empty, as your host builds it
    }

    protected function hits(): RuleHitsInterface&RuleHitsReportInterface
    {
        return new MyRuleHits($this->testConnection(), keepDays: 90);   // no run recorded
    }

    protected function age(int $days): void
    {
        // every run recorded so far, and its hits, $days days older
    }
}
```

Each check writes a set, `HITS_CHECK · ORDER` (a rule with a sub-rule, and a second rule), one active rule in a set
no one asks for and one switched off, then evaluates the set through the PHP engine, timed, and records each run with
your recorder, as `EvaluationController` does:

| Check | It checks |
|---|---|
| `eachRunAndEachRulesHitIsWhatTheReportSays` | Two runs, four hits; `recording_since` the time of the oldest run kept (within two days of now, for your server's time zone); each rule's hits, passes, failures and drops; the rule that decided its set; the sub-rule that missed under it, in the run its rule passed; each rule's time, whole microseconds. Recording logs nothing at WARNING or above |
| `aRuleOrASubRuleThatDropsOutIsCountedAsDroppedNeverAsFailed` | Two rules more, reading a field the order hasn't: the one that drops out has its hit, counted as dropped, neither passed nor failed, and decides nothing; the sub-rule that drops out under a rule that passed is said as `DROPPED` |
| `withNoRunNothingIsCountedAndNoRecordingIsSaid` | With no run kept: no runs, no hits, `recording_since` `null`, and every active rule never met |
| `aPagesRunOfItsOwnSetsRulesIsRecorded` | A page's run (the browser engine's, port `js`, as `HitsController` hands it on) that names only its own set's rules is recorded as the server's is, each rule's hit with it: never refused |
| `anActiveRuleNoRunReachedIsNeverMetAndASwitchedOffOneIsNotListed` | The active rule no run reached is never met, with its description; the switched-off one is not listed |
| `aRunOlderThanTheDaysYourRecorderKeepsIsGoneByTheNextReport` | A run 91 days old is gone by the next report from a recorder that keeps 90; one 30 days old is kept, its hits with it; the report reads its window alone |
| `aRunNamingARuleOutsideItsSetIsRefusedAndNothingOfItRecorded` | A run whose hits name a rule of another set throws `InvalidArgumentException`, and nothing of it is recorded |
| `aDeletedRuleTakesItsHitsWithIt` | A deleted rule's hits are gone; its run stays |
| `daysOutOfRangeAreRefused` | A report of 0 or 3651 days throws `InvalidArgumentException` |

## Your write conflicts

The Rule Editor saves a rule once more only when the store throws `Repositories\WriteConflictException`:
another write reached the same set at the same moment, and nothing of this one was stored. A store that many
servers write to (a database) extends `RuleWriteConflictContractTestCase`, giving the store **empty** and two
ways to make it fail as your database reports it, through your own test seam (a connection double, a second
connection):

```php
use LogicTapcraft\Repositories\RuleRepositoryInterface;
use LogicTapcraft\Testing\RuleWriteConflictContractTestCase;

final class RuleWriteConflictTest extends RuleWriteConflictContractTestCase
{
    protected function store(): RuleRepositoryInterface
    {
        return new MyRuleStore($this->connection = $this->freshTestConnection());   // empty
    }

    protected function conflictOnNextWrite(RuleRepositoryInterface $store): void
    {
        $this->connection->failNextWrite(new PDOException('Deadlock found …'));   // a conflict, from its first statement
    }

    protected function loseTheNextAnswer(RuleRepositoryInterface $store): void
    {
        $this->connection->failNextCommitAfterStoring(new PDOException('MySQL server has gone away'));
    }
}
```

Each check writes rules of one set, `CONFLICT_CHECK · ONE_SET`:

| Check | It checks |
|---|---|
| `aNewRuleThatMeetsAConflictIsThrownAsOneAndStoresNothing` | A new rule that meets a conflict is thrown as `WriteConflictException`, nothing of it stored; tried again, it is stored |
| `aMoveThatMeetsAConflictMovesNothing` | A move that meets a conflict is thrown as `WriteConflictException`, none of its moves stored; tried again, it is moved |
| `aLostAnswerIsNeverThrownAsAConflict` | A write stored but its answer lost is thrown as anything but `WriteConflictException`, so it is never saved twice |

The shipped `RuleRepository` passes it (MySQL's 1062, 1213 and 1205 are its conflicts). A store that writes under a
lock of its own, as the shipped file stores do, meets no conflict and needs no such check.

## Your wiring

Extend `WiringContractTestCase` once, giving every piece as your host builds it: your
`EvaluationController`, a request your rules answer, your config, and your access control with at least
one user and section it allows and one it refuses.

```php
use LogicTapcraft\Access\AccessControlInterface;
use LogicTapcraft\Controllers\EvaluationController;
use LogicTapcraft\Testing\WiringContractTestCase;

final class LogicTapcraftWiringTest extends WiringContractTestCase
{
    protected function evaluation(): EvaluationController
    {
        return MyHost::evaluationController();                  // its rule store, data sources and logger
    }

    protected function request(): array
    {
        return ['type' => 'FORM_LOAD', 'area' => 'TIME_OFF_REQUEST',
            'data_sources' => ['request' => ['days' => 6]], 'load' => ['policy' => ['office' => 'harbor']]];
    }

    protected function config(): mixed
    {
        return require __DIR__ . '/../../logictapcraft.config.php';
    }

    protected function access(string $user): AccessControlInterface
    {
        return MyHost::accessControlFor($user);                 // as it is with $user signed in ('' for no one)
    }

    protected function allowed(): array
    {
        return [['manager@example.com', 'rules']];
    }

    protected function refused(): array
    {
        return [['learner@example.com', 'rules']];
    }
}
```

| You give | | It checks |
|---|---|---|
| `evaluation()`, `request()` | required | `handle()` answers the request `200` with the envelope `{success, data, error, error_code}`, its data the result (`success`, `conclusion_by`, `conclusion_notice`, `evaluations`, `warnings`, `failed_without_blocking`, `reactions`); every rule of the set is evaluated and none drops out (no `engine_error`), so the rule store, the data sources and the request are wired together; a body that is not a request (`[1]`, no area) is refused `422 VALIDATION_ERROR` |
| `config()` | required | `LogicTapcraftConfig::fromArray()` accepts it |
| `access()` and `allowed()`, at least one pair | required | For each `[user, section]`: `user()` names the user acting, `allows()` lets them in and the section's gate does; a section it does not know is refused |
| `access()` and `refused()`, at least one pair | required | For each `[user, section]`: `allows()` refuses and the section's gate answers `NOT_ALLOWED` |
| `access()` | required | With no one signed in (`access('')`), `user()` is `''` and every shipped section (`demo`, `practice`, `rules`) refuses `403 NO_USER` |

An empty list fails its check, naming its method; a pair that is not two strings fails too. The worked example wires the
package's own pieces: a config in the template's form, an `EvaluationController` over a rule file and
a `FileDataSource`, and the shipped `ConfiguredAccessControl`, its users read from the config by level.

## Your backend (JavaScript)

The JS engine reaches your backend through your transport. `checkBackend()`, in the package's
`public/testing/backendContract.js` (served at `/logictapcraft/testing/`), holds what your backend answers
there to what the engine reads. It is a plain module: run it in a script of a page that reaches your backend, or from any test runner.
In the browser's console, which takes no `import … from`, write the first line as
`const { checkBackend, formatReport } = await import('/logictapcraft/testing/backendContract.js')`, with `transport` one the console can see.

```js
import { checkBackend, formatReport } from '/logictapcraft/testing/backendContract.js';

const report = await checkBackend({
    transport,                                                    // yours, as you pass it to createLogicTapcraft()
    source: { name: 'policy', answered: 'harbor', other: 'lakeside', noRecord: 'nowhere', refused: '../harbor' },
    ruleStore: true,                                              // the kit's rules are in your store; false: it serves no Tap Rules
});
console.log(formatReport(report));                                // ends BACKEND CONTRACT OK, or names what failed
```

| You give | | It checks |
|---|---|---|
| `transport` | required | Every request goes through it, as the engine sends it |
| `source.name`, `source.answered`: one of your sources, and a key it has a record for | required | `fetch_requested_data_source` answers `{success: true, data}`, the data JSON (no `NaN`, `undefined`, function or class instance) and holding the record, as the `DataLoader` reads it. A source your backend has not registered is refused `not_found` |
| `source.other`: another key with a record | required | Its answer differs |
| `source.noRecord`: a well-formed key with no record | required | Refused `{success: false}` with `error_code` `no_record` (or none), and the `DataLoader` resolves `null` |
| `source.refused`: a key your backend refuses (malformed, or not this caller's) | required | Refused with an `error_code` in `SOURCE_REASONS` and its `error`, a plain sentence; the `DataLoader` reads that reason |
| `source.params` | optional | Extra request fields, sent with every source request |
| `ruleStore: true`, once [the kit's rules](#your-rule-store) are in your store | required: `true` or `false` | `get_tap_rules` for `KIT` · `STORE` answers `{success: true, data}`, each row reading through `Rule.js` exactly as written (the switched-off rule may be left out), none extra; each probe (`kit`, `KIT `, `KÍT`, …) answers an empty set |
| `ruleStore: false`, for a backend that serves no Tap Rules | | `get_tap_rules` for `KIT` · `STORE` is refused (a `{success: false}` answer or an HTTP error), never answered |
| `read` | optional in a browser, required under Node | `() => the kit's rules file, parsed`: how the rule store checks get `rule-store-check.json`. Left out, the check fetches it from beside `backendContract.js`, which a browser can and Node cannot (Node's `fetch` refuses a `file:` address) |
| `timeout` | optional | Milliseconds to wait for each answer (10000) |

**Under Node** (`node --test`, say), read the kit's rules file from disk and pass it as `read`:

```js
import { readFile } from 'node:fs/promises';

const read = async () => JSON.parse(await readFile(
    'vendor/hogansdesign/logictapcraft/public/testing/rule-store-check.json', 'utf8'));
const report = await checkBackend({ transport, source, ruleStore: true, read });
```

An option not given, or a source key left out, is refused at once, naming it; nothing skips, and the
report is `ok` only when every check that ran passed. A refusal may come in a `200`'s body or in an
HTTP error's (`responseJSON`), as the `DataLoader` reads either. The package's own
`Controllers\DataSourceController`, reached through the shipped `httpTransport`, passes the source
checks, and its `Controllers\TapRulesController`, reached through `httpTransport` at `endpoints.tapRules`, the
rule store checks (`ruleStore: true`); through an `httpTransport` whose config names no `endpoints.tapRules`,
give `ruleStore: false`.
