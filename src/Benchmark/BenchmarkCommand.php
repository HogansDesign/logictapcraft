<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Benchmark;

use RuntimeException;
use LogicTapcraft\Cases\RuleCases;

/**
 * What LogicTapcraft costs on your machine, with PHP alone: vendor/bin/logictapcraft-benchmark. A Markdown report on
 * stdout, the machine and the method first.
 *
 *   vendor/bin/logictapcraft-benchmark                    decide and files: the package's worked examples, then the file store
 *   vendor/bin/logictapcraft-benchmark decide rules/      deciding, on your rules folder's cases (the layout logictapcraft-cases reads)
 *   vendor/bin/logictapcraft-benchmark files              the file store and file data sources alone
 *   vendor/bin/logictapcraft-benchmark --quick ...        a shorter run, for a rough look
 *
 * decide times the engine deciding with the rules and the data in hand (Deciding); files times the package's file
 * store and file data sources on data it builds in a temporary folder and removes (FileLoading). Neither needs a
 * database, a server or anything of your implementation. It exits 0 with the report, 1 when a part cannot run (a
 * rules folder out of form, a case that throws), 2 when it is asked wrongly.
 */
final class BenchmarkCommand
{
    public const string USAGE = 'usage: logictapcraft-benchmark [decide] [files] [--quick] [<rules-folder>]';

    /** What files needs: its largest file decoded peaks near 340 MB, so a lower memory_limit is raised to this for it, and put back after when the process has let go of it. */
    public const string FILES_MEMORY = '512M';

    /** The package's worked examples, the rules folder decide times when none is named. */
    public const string EXAMPLES = __DIR__ . '/../../examples';

    /**
     * @param string|null $tmp where files builds its data (a new folder in it, removed after); null for the system's
     * @param array{rules: int, revisions: int, records: int, rows: int} $fileSizes the data files builds
     * @param list<int>|null $setSizes the sets decide times; null for 1, 10, 100 and 999
     */
    public function __construct(
        private readonly ?string $tmp = null,
        private readonly array $fileSizes = FileLoading::SIZES,
        private readonly ?array $setSizes = null,
    ) {
    }

    /**
     * @param list<string> $args the arguments after the command's name
     * @return array{code: int, out: string, err: string} the exit code, and what to print on stdout and stderr
     */
    public function run(array $args): array
    {
        $parts = [];
        $folders = [];
        $quick = false;
        foreach ($args as $arg) {
            if ($arg === '--quick') {
                $quick = true;
            } elseif ($arg === 'decide' || $arg === 'files') {
                $parts[$arg] = true;
            } elseif (str_starts_with($arg, '-')) {
                return self::wrong("no option {$arg}");
            } else {
                $folders[] = $arg;
            }
        }
        if (count($folders) > 1) {
            return self::wrong('name one rules folder at most');
        }
        if ($folders !== [] && $parts !== [] && !isset($parts['decide'])) {
            return self::wrong('a rules folder is for decide');
        }
        if ($parts === []) {
            $parts = $folders === [] ? ['decide' => true, 'files' => true] : ['decide' => true];
        }
        $folder = $folders[0] ?? self::EXAMPLES;

        $memory = (string) ini_get('memory_limit');
        $raise = isset($parts['files']) && self::bytes($memory) !== -1 && self::bytes($memory) < self::bytes(self::FILES_MEMORY);
        $kept = '';
        try {
            $machine = $this->machine($quick);
            if ($raise) {
                $machine['Memory'] = "memory_limit {$memory}, raised to " . self::FILES_MEMORY . ' for files: its largest file decoded needs it';
            }
            $out = Report::header($machine);
            if (isset($parts['decide'])) {
                $out .= "\n" . $this->decide($folder, $folders === [], $quick);
            }
            if (isset($parts['files'])) {
                if ($raise) {
                    ini_set('memory_limit', self::FILES_MEMORY);
                }
                $out .= "\n" . $this->files($quick);
            }
            $result = ['code' => 0, 'out' => $out, 'err' => ''];
        } catch (RuntimeException $e) {
            $result = ['code' => 1, 'out' => '', 'err' => "logictapcraft-benchmark: {$e->getMessage()}\n"];
        } finally {
            if ($raise) {
                // What files held let go, and PHP's caches of it handed back, before the old limit is put back.
                gc_collect_cycles();
                gc_mem_caches();
                $held = memory_get_usage(true);
                if (!self::restoreMemoryLimit($memory, $held)) {
                    $kept = 'logictapcraft-benchmark: memory_limit left at ' . self::FILES_MEMORY . ": this process still holds {$held} bytes, more than its {$memory}\n";
                }
            }
        }
        return ['code' => $result['code'], 'out' => $result['out'], 'err' => $result['err'] . $kept];
    }

    /**
     * Puts memory_limit back to $memory, unless the process holds as much or more ($held, its memory_get_usage(true)):
     * PHP refuses a limit below what is in use. False when it is left as it is.
     */
    public static function restoreMemoryLimit(string $memory, int $held): bool
    {
        return $held < self::bytes($memory) && ini_set('memory_limit', $memory) !== false;
    }

    private function decide(string $folder, bool $examples, bool $quick): string
    {
        $rules = RuleCases::fromFolder($folder);
        if ($rules->problems() !== []) {
            throw new RuntimeException("{$folder} is not a rules folder vendor/bin/logictapcraft-cases can read:\n  " . implode("\n  ", $rules->problems()));
        }
        $perCase = $quick ? 2 : 20;
        $deciding = new Deciding(new Timing(minMs: $perCase, minRuns: 20, maxRuns: 500, warm: 5), $this->setSizes);
        $name = $examples ? "the package's worked examples (examples/)" : $folder;
        $cases = array_map(static fn(array $row): array => $row + ['detail' => "{$row['cases']} case" . ($row['cases'] === 1 ? '' : 's') . ', each by its median'],
            $deciding->ruleCases($rules));
        $sets = array_map(static fn(array $row): array => $row + ['detail' => 'every copy run in full'], $deciding->scaleSets());
        return Report::table('Deciding: rules and data in hand, no I/O',
            'One decision as a request makes it: the engine built over the rules and the data, then the evaluation. '
            . "The cases are {$name}, each timed for at least {$perCase} ms: a set's median and p95 are across its cases, each case by its own "
            . 'median, and Runs counts the cases. The sets are copies of one gate-and-limit rule: their median and p95 are across calls.',
            $cases + $sets);
    }

    private function files(bool $quick): string
    {
        $slow = $quick ? new Timing(minMs: 20, minRuns: 3, maxRuns: 10, warm: 1) : new Timing(minMs: 200, minRuns: 5, maxRuns: 50, warm: 1);
        $fast = $quick ? new Timing(minMs: 10, minRuns: 10, maxRuns: 200, warm: 1) : new Timing(minMs: 100, minRuns: 20, maxRuns: 2000, warm: 3);
        $work = rtrim($this->tmp ?? sys_get_temp_dir(), '/') . '/logictapcraft-benchmark-' . bin2hex(random_bytes(6));
        if (!mkdir($work, 0700)) {
            throw new RuntimeException("cannot make a folder for the data at {$work}");
        }
        try {
            $rows = (new FileLoading($slow, $fast, $this->fileSizes))->rows($work);
        } finally {
            self::remove($work);
        }
        return Report::table('Loading: the file store and file data sources',
            'Data built for the run in a temporary folder and removed after. A new store or source each call pays the whole decode; '
            . 'one kept pays it once, until the file changes.', $rows);
    }

    /** @return array<string, string> the machine and the method, as the report's header shows them */
    private function machine(bool $quick): array
    {
        $cpu = '';
        $cores = 0;
        if (is_readable('/proc/cpuinfo')) {
            $info = (string) file_get_contents('/proc/cpuinfo');
            $cores = preg_match_all('/^processor\s*:/m', $info);
            $cpu = preg_match('/^model name\s*:\s*(.+)$/mD', $info, $m) === 1 ? trim($m[1]) . ', ' : '';
        }
        $xdebug = extension_loaded('xdebug') ? ((string) (getenv('XDEBUG_MODE') ?: ini_get('xdebug.mode')) ?: 'off') : 'not loaded';
        $opcache = extension_loaded('Zend OPcache') && in_array(strtolower((string) ini_get('opcache.enable_cli')), ['1', 'on', 'true', 'yes'], true) ? 'on' : 'off';
        return [
            'Machine' => $cpu . ($cores > 0 ? "{$cores} cores, " : '') . php_uname('s') . ' ' . php_uname('r') . ' ' . php_uname('m'),
            'PHP' => PHP_VERSION . ", opcache {$opcache} (CLI), Xdebug {$xdebug}" . ($xdebug !== 'off' && $xdebug !== 'not loaded' ? ': every number is slower than it would be with Xdebug off' : ''),
            'When' => date('Y-m-d H:i:s T'),
            'Method' => 'each call timed on its own after warm-up calls; median and 95th percentile by nearest rank'
                . ($quick ? '; --quick, shorter samples' : '') . '. One run on one machine: compare runs on the same machine, never across machines',
        ];
    }

    /** A memory_limit in bytes, as PHP reads one ("128M", "1G", "-1" for none). */
    public static function bytes(string $limit): int
    {
        $limit = trim($limit);
        if ($limit === '' || $limit === '-1') {
            return -1;
        }
        $unit = strtolower(substr($limit, -1));
        $number = (int) $limit;
        return match ($unit) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /** @return array{code: int, out: string, err: string} */
    private static function wrong(string $why): array
    {
        return ['code' => 2, 'out' => '', 'err' => "logictapcraft-benchmark: {$why}\n" . self::USAGE . "\n"];
    }

    /** The folder files built, and everything in it. */
    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::remove("{$path}/{$entry}");
                }
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }
}
