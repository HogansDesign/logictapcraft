<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace SwitchCraft\Testing\Demo;

use DateTimeImmutable;
use DateTimeZone;
use SwitchCraft\Demo\HeadlessDemo;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;

/**
 * The headless demo (bin/switchcraft-demo): the demo's own files, run by the PHP engine on the pinned
 * clock (2026-11-15), data loaded first, then the rule set.
 */
final class HeadlessDemoTest extends DemoTestCase
{
    private const string DEMO = self::PUBLIC_DIR . '/demo';

    private HeadlessDemo $demo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->demo = new HeadlessDemo(self::DEMO, $this->logger, $this->now);
    }

    #[Test]
    public function itRunsTheDemosRuleSetFromItsFiles(): void
    {
        self::assertSame(['type' => 'SC_DEMO_FORM_LOAD', 'area' => 'TIME_OFF_REQUEST', 'rules' => 7, 'cases' => 5, 'today' => '2026-11-15'], $this->demo->about());
    }

    #[Test]
    public function eachCaseReachesItsVerdict(): void
    {
        $verdicts = array_map(static fn(array $run): array => [
            $run['request']['who'],
            $run['result']['success'],
            $run['result']['success'] ? null : $run['result']['conclusion_notice'],
            array_column($run['result']['warnings'], 'message'),
            self::droppedText($run['result']),
        ], $this->demo->runAll());

        $quick = 'Longer than quick approval: it may take a little longer.';
        self::assertSame([
            ['Sam Rivera', true, null, [$quick], null],
            ['Sam Rivera', false, "That's more days at once than your office allows. Split the request, or contact HR.", [$quick], null],
            ['Sam Rivera', false, 'That start date is a company holiday. Pick a working day.', [], null],
            ['Priya Shah', false, 'In your first year, your office allows fewer days at once.', [], null],
            ['Diego Morales', true, null, ["For this many sick days, your office needs a doctor's note."], null],
        ], $verdicts);
    }

    #[Test]
    public function aFieldLeftOutTakesTheFormsDefault(): void
    {
        $request = $this->demo->run('defaults', [])['request'];

        self::assertSame('Sam Rivera', $request['who'], 'signed in as sam, the module\'s default');
        self::assertArrayNotHasKey('employee', $request, 'the form never asks who is filling it in');
        self::assertSame('Vacation', $request['type']);
        self::assertSame('6', $request['days']);
        self::assertSame('2026-12-06', $request['start'], 'today + 21 days');
    }

    #[Test]
    public function theSignedInUserIsThePagesAndPicksTheRecords(): void
    {
        $run = $this->demo->run('diego', [], 'diego');

        self::assertSame('Diego Morales', $run['request']['who']);
        self::assertSame('Sam Rivera', $this->demo->run('a form field is not the user', ['employee' => 'diego'])['request']['who'],
            'a form field named employee picks nothing: the user is page.user');
    }

    #[Test]
    public function startDatesAreRelativeToToday(): void
    {
        self::assertSame('2026-11-18', $this->demo->run('in three days', ['start' => '+3'])['request']['start']);
        self::assertSame('2026-12-24', $this->demo->run('next holiday', ['start' => 'next-holiday'])['request']['start'],
            "Harbor's next holiday after 2026-11-15 (11-11 has passed)");
        self::assertSame('2027-01-15', $this->demo->run('a date', ['start' => '2027-01-15'])['request']['start']);
    }

    #[Test]
    public function aDefaultOrRelativeStartMovesPastTheOfficesHolidaysAndAWrittenDateIsKept(): void
    {
        $demo = new HeadlessDemo(self::DEMO, $this->logger, new DateTimeImmutable('2026-12-03 12:00:00', new DateTimeZone('UTC')));

        $default = $demo->run('default', []);
        self::assertSame('2026-12-26', $default['request']['start'], "today + 21 is 12-24, and Harbor's 12-24 and 12-25 are holidays");
        self::assertTrue($default['result']['success'], 'the default request is not stopped by a holiday');
        self::assertSame('2026-12-26', $demo->run('+21', ['start' => '+21'])['request']['start'], 'a +N moves too');
        self::assertSame('2026-12-08', $demo->run('+4 for Priya', ['start' => '+4'], 'priya')['request']['start'],
            "the signed-in employee's office decides: 12-07 is a Lakeside holiday, a working day at Harbor");
        self::assertSame('2026-12-07', $demo->run('+4 for Sam', ['start' => '+4'])['request']['start']);
        self::assertSame('2026-12-24', $demo->run('a written holiday', ['start' => '2026-12-24'])['request']['start'], 'a written date is kept');
        self::assertSame('2026-12-24', $demo->run('next holiday', ['start' => 'next-holiday'])['request']['start'], 'next-holiday is one on purpose');
    }

    #[Test]
    public function aRecordThatIsNotThereDropsOnlyTheRulesThatReadItNeverTheRun(): void
    {
        $result = $this->demo->run('nobody', [], 'nobody')['result'];

        self::assertNotSame('engine', $result['conclusion_by'], 'the run is not stopped');
        self::assertStringContainsString('data source "employee" is unavailable (no_record; loaded with {"foreign_key":"nobody"})', self::droppedText($result));
        self::assertStringStartsWith('Rule ', self::droppedText($result), 'each entry names a rule that dropped out');
    }

    #[Test]
    public function theTextSaysWhatHappenedToEachRequest(): void
    {
        $text = $this->demo->render($this->demo->runAll());

        self::assertStringStartsWith('SwitchCraft demo: the SC_DEMO_FORM_LOAD · TIME_OFF_REQUEST rule set (7 rules), today 2026-11-15 (UTC)', $text);
        self::assertStringContainsString("1. Sam asks for 6 days of vacation, three weeks out\n   Sam Rivera · Vacation · 6 days from 2026-12-06\n   → goes through, with 1 warning\n     WARN  Longer than quick approval", $text);
        self::assertStringContainsString("   → stopped\n     STOP  That start date is a company holiday. Pick a working day.", $text);
        self::assertStringNotContainsString('ERROR', $text);
    }

    #[Test]
    public function aRecurringScheduleBecomesTheNextTwelveMonthsOfDates(): void
    {
        $schedule = ['office' => 'X', 'recurring' => [['on' => '12-25', 'name' => 'Christmas'], ['on' => '01-01', 'name' => 'New Year'], ['on' => '11-15', 'name' => 'Today'], ['on' => '02-29', 'name' => 'Leap day']]];

        $resolved = HeadlessDemo::resolveSchedule($schedule, new DateTimeImmutable('2026-11-15T18:30:00', new DateTimeZone('UTC')));

        self::assertSame(['2026-11-15', '2026-12-25', '2027-01-01'], $resolved['dates'], 'today counts, a year out does not, no 02-29 in 2027');
        self::assertSame('Christmas', $resolved['names']['2026-12-25']);
        self::assertArrayNotHasKey('recurring', $resolved);
        self::assertSame('X', $resolved['office']);
    }

    #[Test]
    public function aLeapDayIsKeptInALeapYear(): void
    {
        $resolved = HeadlessDemo::resolveSchedule(['recurring' => [['on' => '02-29', 'name' => 'Leap day']]], new DateTimeImmutable('2027-06-01', new DateTimeZone('UTC')));

        self::assertSame(['2028-02-29'], $resolved['dates']);
    }

    #[Test]
    public function dataWithoutASchedulePassesThroughUnchanged(): void
    {
        self::assertSame(['max_days' => 10], HeadlessDemo::resolveSchedule(['max_days' => 10], $this->now));
    }

    #[Test]
    public function aFolderWithoutTheDemoFilesIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HeadlessDemo($this->scratch(), $this->logger, $this->now);
    }

    #[Test]
    public function theDemosFormAndRuleSetAreThePageModuleItNames(): void
    {
        $module = HeadlessDemo::module(self::DEMO);
        self::assertSame('time-off-request', $module['name']);
        self::assertSame(['type' => 'SC_DEMO_FORM_LOAD', 'area' => 'TIME_OFF_REQUEST'], $module['ruleset']);
        self::assertSame(realpath(self::DEMO . '/../modules/time-off-request/rules.json'), realpath(HeadlessDemo::rulesFile(self::DEMO)));
    }

    #[Test]
    public function aModuleNameThatIsNotAFolderNameIsRefused(): void
    {
        foreach ([null, '', '../demo', 'Time-Off', 'a/b', 'x.json', 7] as $name) {
            $demo = $this->site(['module' => $name], null);
            $e = self::thrown(static fn() => HeadlessDemo::module($demo), InvalidArgumentException::class);
            self::assertNotNull($e, json_encode($name));
            self::assertStringContainsString('demo.json: module must name a folder of public/modules/', $e->getMessage());
        }
    }

    #[Test]
    public function aModuleWithoutATypeAndAreaIsRefused(): void
    {
        foreach ([[], ['ruleset' => 'FORM_LOAD'], ['ruleset' => ['type' => 'FORM_LOAD']], ['ruleset' => ['type' => 'A', 'area' => 2]]] as $definition) {
            $demo = $this->site(['module' => 'form'], $definition);
            $e = self::thrown(static fn() => HeadlessDemo::module($demo), InvalidArgumentException::class);
            self::assertNotNull($e, json_encode($definition));
            self::assertSame('modules/form/module.json: ruleset must hold a type and an area', $e->getMessage());
        }
        $demo = $this->site(['module' => 'form'], ['ruleset' => ['type' => 'A', 'area' => 'B']]);
        self::assertSame(['type' => 'A', 'area' => 'B'], HeadlessDemo::module($demo)['ruleset']);
    }

    #[Test]
    public function theSourcesAreTheModulesLoadersInItsOrderReadFromTheFolderGiven(): void
    {
        $loaders = array_values(array_filter(HeadlessDemo::module(self::DEMO)['sources'], static fn(array $s): bool => $s['kind'] === 'loader'));
        $folder = $this->scratch();
        $this->scratch('holidays.json', '{"harbor": {"office": "O\'Hogan \\"x\\"", "recurring": [{"on": "12-25", "name": "Christmas Day"}]}}');
        $this->scratch('policy.json', '{"harbor": {"max_days": 10}, "lakeside": {"max_days": 7}}');

        $sources = HeadlessDemo::sources(self::DEMO, $folder, fn(): DateTimeImmutable => $this->now);

        self::assertSame(['employee', 'policy', 'holidays'], array_column($loaders, 'name'));
        self::assertSame(array_column($loaders, 'name'), array_map(static fn($s): string => $s->getName(), $sources));
        self::assertSame(['office' => 'O\'Hogan "x"', 'dates' => ['2026-12-25'], 'names' => ['2026-12-25' => 'Christmas Day']], $sources[2]->fetch(['foreign_key' => 'harbor']), 'read from the folder given, recurring days as dates');
        self::assertSame(['max_days' => 10], $sources[1]->fetch(['foreign_key' => 'harbor']), 'one file per source, <name>.json: the record the key names');
        self::assertSame(['max_days' => 7], $sources[1]->fetch(['foreign_key' => 'lakeside']));
        self::assertSame('no_record', self::thrown(static fn() => $sources[1]->fetch(['foreign_key' => 'ridgeview']), \SwitchCraft\Exceptions\DataSourceException::class)?->reason,
            'a key with no record in the file is no record');
        self::assertSame([0, 0, 0], array_map(static fn($s): int => $s->getCacheTTL(), $sources), 'the files may be edited by hand');
        self::assertSame('no_record', self::thrown(static fn() => $sources[0]->fetch(['foreign_key' => 'sam']), \SwitchCraft\Exceptions\DataSourceException::class)?->reason,
            'never the package\'s own data/ when another folder is given');
    }

    #[Test]
    public function aModulesOtherSourcesAreNotLoaded(): void
    {
        $demo = $this->site(['module' => 'form'], ['ruleset' => ['type' => 'A', 'area' => 'B'], 'sources' => [
            ['name' => 'request', 'kind' => 'form'], ['name' => 'page', 'kind' => 'page'], ['name' => 'orders', 'kind' => 'loader', 'key' => 'request.id'],
        ]]);

        self::assertSame(['orders'], array_map(static fn($s): string => $s->getName(), HeadlessDemo::sources($demo, $this->scratch())));
    }

    /**
     * A public/ folder in scratch: demo/demo.json and, when given, modules/form/module.json.
     *
     * @param array<string, mixed>      $demoJson
     * @param array<string, mixed>|null $module
     * @return string the demo/ folder
     */
    private function site(array $demoJson, ?array $module): string
    {
        $public = $this->scratch() . '/public-' . bin2hex(random_bytes(4));
        mkdir("$public/demo", 0777, true);
        file_put_contents("$public/demo/demo.json", json_encode($demoJson));
        if ($module !== null) {
            mkdir("$public/modules/form", 0777, true);
            file_put_contents("$public/modules/form/module.json", json_encode($module));
        }
        return "$public/demo";
    }

    /** The demo reads its rule set through the package's file store: a rules.json that is not a rule file is refused in its words. */
    #[Test]
    public function itReadsItsRuleSetThroughTheFileStore(): void
    {
        $public = $this->scratch() . '/public';
        foreach (['demo', 'modules'] as $dir) {
            $from = self::DEMO . "/../$dir";
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $to = "$public/$dir/" . substr($file->getPathname(), strlen($from) + 1);
                @mkdir(dirname($to), 0777, true);
                copy($file->getPathname(), $to);
            }
        }
        $rules = HeadlessDemo::rulesFile("$public/demo");
        self::assertSame(7, (new HeadlessDemo("$public/demo", $this->logger, $this->now))->about()['rules'], 'the copy runs as the package does');

        file_put_contents($rules, '{"rules": {"0": {}}}');
        self::assertSame('A rule file is a JSON object whose "rules" is a list of rules.',
            self::refusal(fn() => new HeadlessDemo("$public/demo", $this->logger, $this->now)));
    }
}
