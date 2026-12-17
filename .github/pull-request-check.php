<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

/*
 * The check on every pull request into this repository's stage or main branch, run by
 * .github/workflows/pull-request.yml. A release reaches main in two hops: a release/<version> branch into
 * stage, then stage into main. Before the first release, trip/<n> branches walked the same road with a
 * change to README.md alone, to prove the road before anything travelled it.
 *
 *   into main:   only from stage
 *   into stage:  trip/<n>          README.md or .github/ alone, and only while the repository holds no version tag
 *                release/<version> a beta or a release, never an alpha; CHANGELOG.md's newest version is it,
 *                                  nothing under [Unreleased], newer than the base's; coverage/TEST-SUMMARY.md says
 *                                  it was built as that release from a clean tree; its tag does not exist yet
 *
 * The workflow gathers the facts git holds; this file reads them and decides, and reaches nothing else:
 *
 *   php .github/pull-request-check.php <into> <branch> <changed-files> <tags> <base-changelog>
 *
 * <changed-files> and <tags> are files of one name a line, <base-changelog> the base branch's CHANGELOG.md (an
 * empty file when it has none); CHANGELOG.md and coverage/TEST-SUMMARY.md are read from the working directory,
 * the pull request's tree. Exit 0 and one line when the pull request is in form, else exit 1 and each problem.
 * It installs nothing: the workflow's next job installs a release as an adopter would, and runs it.
 */

namespace SwitchCraft\Repository;

final class PullRequestCheck
{
    private const string VERSION = '/^\d+\.\d+\.\d+(?:-[0-9A-Za-z]+(?:\.[0-9A-Za-z]+)*)?$/D';
    private const string RELEASE_HEADING = '/^## \[(\d+\.\d+\.\d+(?:-[0-9A-Za-z]+(?:\.[0-9A-Za-z]+)*)?)\] - \d{4}-\d{2}-\d{2}$/m';

    /**
     * @param list<string> $changed the paths the pull request changes
     * @param list<string> $tags    the repository's tags
     * @return list<string> why the pull request may not merge, each one line; empty when it may
     */
    public static function problems(string $into, string $branch, array $changed, array $tags, string $baseChangelog,
        ?string $changelog, ?string $summary): array
    {
        if ($into === 'main') {
            return $branch === 'stage' ? [] : ["main takes a pull request from stage alone, not from {$branch}"];
        }
        if ($into !== 'stage') {
            return ["this check knows pull requests into stage and main, not into {$into}"];
        }
        if (preg_match('#^trip/\d+$#D', $branch) === 1) {
            return self::trip($changed, $tags);
        }
        if (preg_match('#^release/(.+)$#D', $branch, $m) === 1) {
            return self::release($m[1], $tags, $baseChangelog, $changelog, $summary);
        }
        return ["a pull request into stage comes from trip/<n> or release/<version>, not from {$branch}"];
    }

    /** @param list<string> $changed @param list<string> $tags @return list<string> */
    private static function trip(array $changed, array $tags): array
    {
        $versions = array_values(array_filter($tags, static fn(string $t): bool => preg_match('/^v\d/', $t) === 1));
        if ($versions !== []) {
            return ["trips ended with the first release: the repository holds {$versions[0]}"];
        }
        if ($changed === []) {
            return ['a trip changes something'];
        }
        $problems = [];
        foreach ($changed as $path) {
            if ($path !== 'README.md' && !str_starts_with($path, '.github/')) {
                $problems[] = "a trip changes README.md or .github/ alone, not {$path}";
            }
        }
        return $problems;
    }

    /** @param list<string> $tags @return list<string> */
    private static function release(string $version, array $tags, string $baseChangelog, ?string $changelog, ?string $summary): array
    {
        if (preg_match(self::VERSION, $version) !== 1) {
            return ["release/{$version} names no version (semantic, with no leading v: release/0.1.0-beta.1)"];
        }
        $problems = [];
        if (str_contains($version, '-alpha')) {
            $problems[] = "{$version} is an alpha: this repository takes betas and releases";
        }
        if (in_array("v{$version}", $tags, true)) {
            $problems[] = "v{$version} exists already: a version is released once";
        }
        if ($changelog === null) {
            $problems[] = 'the pull request has no CHANGELOG.md';
        } else {
            $newest = self::newest($changelog);
            if ($newest !== $version) {
                $problems[] = "CHANGELOG.md's newest version is " . ($newest ?? 'none') . ", not {$version}";
            }
            if (self::unreleasedHoldsChanges($changelog)) {
                $problems[] = "CHANGELOG.md's [Unreleased] holds changes that are not in {$version}";
            }
            $was = self::newest($baseChangelog);
            if ($was !== null && !self::newer($version, $was)) {
                $problems[] = "{$version} is not newer than {$was}, the version stage holds";
            }
        }
        $quoted = preg_quote($version, '/');
        if ($summary === null) {
            $problems[] = 'the pull request has no coverage/TEST-SUMMARY.md';
        } elseif (preg_match("/^\\*\\*Release {$quoted}\\*\\*, built from commit `[0-9a-f]{40}`, tested /m", $summary) !== 1) {
            $problems[] = "coverage/TEST-SUMMARY.md does not say it is release {$version}, built from a commit with nothing uncommitted";
        }
        return $problems;
    }

    private static function newest(string $changelog): ?string
    {
        return preg_match(self::RELEASE_HEADING, $changelog, $m) === 1 ? $m[1] : null;
    }

    private static function unreleasedHoldsChanges(string $changelog): bool
    {
        return preg_match('/^## \[Unreleased\]\s*$(.*?)(?=^## \[|\z)/ms', $changelog, $m) === 1
            && preg_match('/^\s*- \S/m', $m[1]) === 1;
    }

    /** Semantic order: a pre-release before its release, its identifiers compared part by part. */
    private static function newer(string $version, string $than): bool
    {
        $comparable = static function (string $v): string {
            [$core, $pre] = array_pad(explode('-', $v, 2), 2, null);
            return $pre === null ? $core : $core . '-' . str_replace('.', '-', $pre);
        };
        return version_compare($comparable($version), $comparable($than), '>');
    }

    /** @param list<string> $argv @return int the exit code */
    public static function main(array $argv): int
    {
        if (count($argv) !== 6) {
            fwrite(STDERR, "usage: php .github/pull-request-check.php <into> <branch> <changed-files> <tags> <base-changelog>\n");
            return 2;
        }
        [, $into, $branch, $changedFile, $tagsFile, $baseFile] = $argv;
        $lines = static fn(string $file): array => array_values(array_filter(array_map('trim', file($file) ?: []), 'strlen'));
        $read = static fn(string $file): ?string => is_file($file) ? (string) file_get_contents($file) : null;
        $problems = self::problems($into, $branch, $lines($changedFile), $lines($tagsFile), (string) $read($baseFile),
            $read('CHANGELOG.md'), $read('coverage/TEST-SUMMARY.md'));
        if ($problems === []) {
            echo "PULL REQUEST CHECK OK: {$branch} into {$into}\n";
            return 0;
        }
        foreach ($problems as $problem) {
            echo "PULL REQUEST CHECK FAILED: {$problem}\n";
        }
        return 1;
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(PullRequestCheck::main($argv));
}
