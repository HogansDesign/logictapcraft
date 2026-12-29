<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\DataSource\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * What the shipped tests share, for a PHPUnit TestCase: a scratch folder of the test's own (in the
 * system's temporary folder; call removeScratch() in tearDown()), the refusal a piece of code throws, and
 * a strict comparison of values that hold objects. Use it in your own tests too.
 */
trait TestHelpers
{
    private ?string $scratchDir = null;

    /**
     * The test's own folder (made on first use, removed by removeScratch()). With a name, writes that file
     * there (its folders made as needed) and returns its path.
     */
    protected function scratch(?string $file = null, string $contents = ''): string
    {
        $this->scratchDir ??= sys_get_temp_dir() . '/logictapcraft-test-' . bin2hex(random_bytes(8));
        if (!is_dir($this->scratchDir)) {
            mkdir($this->scratchDir, 0777, true);
        }
        if ($file === null) {
            return $this->scratchDir;
        }
        $path = "{$this->scratchDir}/{$file}";
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
        return $path;
    }

    /** Removes the scratch folder and everything in it. */
    protected function removeScratch(): void
    {
        if ($this->scratchDir !== null && is_dir($this->scratchDir)) {
            $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->scratchDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($walk as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($this->scratchDir);
        }
        $this->scratchDir = null;
    }

    /**
     * What $code throws (of $type), or null when it throws nothing. A failed assertion, and an Error when
     * $type is not one, is thrown on, never caught here.
     *
     * @param class-string<Throwable> $type
     */
    protected static function thrown(callable $code, string $type = Throwable::class): ?Throwable
    {
        try {
            $code();
        } catch (\PHPUnit\Framework\Exception $e) {
            throw $e;
        } catch (Throwable $e) {
            // A broken test or broken code (an Error) is never the refusal a test asks for.
            if (!$e instanceof $type || ($e instanceof \Error && !is_a($type, \Error::class, true))) {
                throw $e;
            }
            return $e;
        }
        return null;
    }

    /** The message of what $code throws, or null when it throws nothing. */
    protected static function refusal(callable $code): ?string
    {
        return self::thrown($code)?->getMessage();
    }

    /**
     * $actual is $expected exactly: every type, key and key order, and every object of the same class
     * with the same properties (assertSame() asks two objects to be the one instance; assertEquals() lets
     * "3" pass for 3).
     */
    protected static function assertIdentical(mixed $expected, mixed $actual, string $message = ''): void
    {
        \PHPUnit\Framework\Assert::assertSame(serialize($expected), serialize($actual), $message);
    }
}
