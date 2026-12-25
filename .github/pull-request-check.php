<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

/*
 * The check on every pull request into this repository's stage or main branch, run by
 * .github/workflows/pull-request.yml. A release reaches main in two hops: a release/<version> branch into
 * stage, then stage into main.
 *
 *   into either:  from a branch of this repository, never a fork's, whatever that branch is called
 *   into main:   only from stage
 *   into stage:  release/<version> a beta or a release, an alpha only where the repository is private; CHANGELOG.md's newest version is it,
 *                                  nothing under [Unreleased], newer than the base's; coverage/TEST-SUMMARY.md says
 *                                  it was built as that release from a clean tree; its tag does not exist yet
 *
 * The workflow gathers the facts git holds; this file reads them and decides, and reaches nothing else:
 *
 *   php .github/pull-request-check.php <into> <branch> <from> <seen> <tags> <base-changelog>
 *
 * <from> is here (a branch of this repository) or fork, <seen> is public or private (the repository), <tags> is a file of one name a line, <base-changelog> the base branch's CHANGELOG.md (an
 * empty file when it has none); CHANGELOG.md and coverage/TEST-SUMMARY.md are read from the working directory,
 * the pull request's tree. Exit 0 and one line when the pull request is in form, else exit 1 and each problem.
 * It installs nothing: the workflow's next job installs a release as an adopter would, and runs it. Whether it can is asked
 * here too, in a private repository alone, where a package may wait for a Tapcraft that is not public yet:
 *
 *   php .github/pull-request-check.php installable <packagist>
 *
 * <packagist> is Packagist's answer about Tapcraft. It prints yes, or no when composer.json needs a version not there.
 */

namespace LogicTapcraft\Repository;

final class PullRequestCheck
{
    private const string VERSION = '/^\d+\.\d+\.\d+(?:-(?:alpha|beta|rc)(?:\.\d+)?)?$/D';
    private const string RELEASE_HEADING = '/^## \[(\d+\.\d+\.\d+(?:-(?:alpha|beta|rc)(?:\.\d+)?)?)\] - \d{4}-\d{2}-\d{2}$/m';

    /**
     * @param bool $fork whether the branch is a fork's: it may carry any name, stage's or a release's too
     * @param bool $private whether the repository is private: only there may a release be an alpha
     * @param list<string> $tags the repository's tags
     * @return list<string> why the pull request may not merge, each one line; empty when it may
     */
    public static function problems(string $into, string $branch, bool $fork, bool $private, array $tags, string $baseChangelog,
        ?string $changelog, ?string $summary): array
    {
        if ($fork) {
            return ["a pull request into {$into} comes from this repository's own branches, not from a fork: a change proposed from one is read, and never merged here"];
        }
        if ($into === 'main') {
            return $branch === 'stage' ? [] : ["main takes a pull request from stage alone, not from {$branch}"];
        }
        if ($into !== 'stage') {
            return ["this check knows pull requests into stage and main, not into {$into}"];
        }
        if (preg_match('#^release/(.+)$#D', $branch, $m) === 1) {
            return self::release($m[1], $private, $tags, $baseChangelog, $changelog, $summary);
        }
        return ["a pull request into stage comes from release/<version>, not from {$branch}"];
    }

    /** @param list<string> $tags @return list<string> */
    private static function release(string $version, bool $private, array $tags, string $baseChangelog, ?string $changelog, ?string $summary): array
    {
        if (preg_match(self::VERSION, $version) !== 1) {
            return ["release/{$version} names no version (semantic, with no leading v: release/0.1.0-beta.1)"];
        }
        $problems = [];
        if (!$private && str_contains($version, '-alpha')) {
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

    /** Whether Packagist holds the oldest Tapcraft a composer.json requires; true when it requires none. */
    public static function installable(string $composer, string $packagist): bool
    {
        $needs = json_decode($composer, true, 512, JSON_THROW_ON_ERROR)['require']['hogansdesign/logictapcraft'] ?? null;
        if ($needs === null) {
            return true;
        }
        $versions = json_decode($packagist, true, 512, JSON_THROW_ON_ERROR)['packages']['hogansdesign/logictapcraft'];
        return in_array('v' . ltrim($needs, '^'), array_column($versions, 'version'), true);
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
        if (count($argv) === 3 && $argv[1] === 'installable') {
            echo self::installable((string) file_get_contents('composer.json'), (string) file_get_contents($argv[2])) ? "yes\n" : "no\n";
            return 0;
        }
        if (count($argv) !== 7 || !in_array($argv[3], ['here', 'fork'], true) || !in_array($argv[4], ['public', 'private'], true)) {
            fwrite(STDERR, "usage: php .github/pull-request-check.php <into> <branch> <here | fork> <public | private> <tags> <base-changelog> | installable <packagist>\n");
            return 2;
        }
        [, $into, $branch, $from, $seen, $tagsFile, $baseFile] = $argv;
        $lines = static fn(string $file): array => array_values(array_filter(array_map('trim', file($file) ?: []), 'strlen'));
        $read = static fn(string $file): ?string => is_file($file) ? (string) file_get_contents($file) : null;
        $problems = self::problems($into, $branch, $from === 'fork', $seen === 'private', $lines($tagsFile), (string) $read($baseFile),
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
