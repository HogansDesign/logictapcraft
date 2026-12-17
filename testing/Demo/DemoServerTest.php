<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace SwitchCraft\Testing\Demo;

use SwitchCraft\Demo\DemoServer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The stand-alone demo's file server: /switchcraft/<path> maps to public/<path>, read-only, and
 * nothing outside public/ (or of an unlisted type) is ever served.
 */
final class DemoServerTest extends DemoTestCase
{
    private DemoServer $server;

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = new DemoServer(self::PUBLIC_DIR);
    }

    #[Test]
    public function theSiteRootRedirectsToTheDemo(): void
    {
        foreach (['/', '/switchcraft', '/switchcraft/', '/?x=1'] as $uri) {
            self::assertSame(['status' => 302, 'location' => '/switchcraft/demo/'], $this->server->resolve($uri), $uri);
        }
    }

    #[Test]
    public function aFolderServesItsIndexPage(): void
    {
        $answer = $this->server->resolve('/switchcraft/demo/');

        self::assertSame(200, $answer['status']);
        self::assertSame(realpath(self::PUBLIC_DIR . '/demo/index.html'), $answer['file']);
        self::assertSame('text/html; charset=utf-8', $answer['type']);
    }

    #[Test]
    public function aFolderNamedWithoutItsSlashIsSentToItWithOne(): void
    {
        self::assertSame(['status' => 302, 'location' => '/switchcraft/demo/'], $this->server->resolve('/switchcraft/demo'));
        self::assertSame(['status' => 302, 'location' => '/switchcraft/demo/?case=2'], $this->server->resolve('/switchcraft/demo?case=2'), 'its query kept');
        self::assertSame(['status' => 404], $this->server->resolve('/switchcraft/js'), 'a folder without an index is still no page');
        self::assertSame(['status' => 404], $this->server->resolve('/switchcraft/demo/../../src'), 'nor is a folder outside public/');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function servedFiles(): iterable
    {
        yield 'the engine' => ['/switchcraft/js/switchcraft.js', '/js/switchcraft.js', 'text/javascript; charset=utf-8'];
        yield 'an engine module' => ['/switchcraft/js/engine/operators.js', '/js/engine/operators.js', 'text/javascript; charset=utf-8'];
        yield 'the demo module' => ['/switchcraft/demo/demo.js', '/demo/demo.js', 'text/javascript; charset=utf-8'];
        yield 'styles' => ['/switchcraft/demo/demo.css', '/demo/demo.css', 'text/css; charset=utf-8'];
        yield 'the demo rules' => ['/switchcraft/modules/time-off-request/rules.json', '/modules/time-off-request/rules.json', 'application/json; charset=utf-8'];
        yield 'a page module' => ['/switchcraft/modules/time-off-request/module.js', '/modules/time-off-request/module.js', 'text/javascript; charset=utf-8'];
        yield "a page module's markup" => ['/switchcraft/modules/time-off-request/page.html', '/modules/time-off-request/page.html', 'text/html; charset=utf-8'];
        yield 'the list of page modules' => ['/switchcraft/modules/index.json', '/modules/index.json', 'application/json; charset=utf-8'];
        yield 'a data source' => ['/switchcraft/demo/data/holidays.json?v=2', '/demo/data/holidays.json', 'application/json; charset=utf-8'];
    }

    #[Test]
    #[DataProvider('servedFiles')]
    public function packageFilesAreServedWithTheirType(string $uri, string $relative, string $type): void
    {
        self::assertSame(
            ['status' => 200, 'file' => realpath(self::PUBLIC_DIR . $relative), 'type' => $type],
            $this->server->resolve($uri)
        );
    }

    /** @return iterable<string, array{string}> */
    public static function refused(): iterable
    {
        yield 'outside the prefix' => ['/composer.json'];
        yield 'a missing file' => ['/switchcraft/demo/missing.json'];
        yield 'climbing out of public/' => ['/switchcraft/../composer.json'];
        yield 'climbing out, encoded' => ['/switchcraft/%2e%2e/composer.json'];
        yield 'climbing out, nested' => ['/switchcraft/demo/../../src/Demo/DemoServer.php'];
        yield 'a null byte' => ['/switchcraft/demo/demo.js%00.html'];
        yield 'a folder without an index' => ['/switchcraft/js/'];
    }

    #[Test]
    #[DataProvider('refused')]
    public function anythingElseIsNotFound(string $uri): void
    {
        self::assertSame(['status' => 404], $this->server->resolve($uri));
    }

    #[Test]
    public function anUnlistedFileTypeIsNotServed(): void
    {
        $this->scratch('page.php', '<?php echo 1;');
        $this->scratch('notes.json', '{}');
        $server = new DemoServer($this->scratch());

        self::assertSame(['status' => 404], $server->resolve('/switchcraft/page.php'));
        self::assertSame(200, $server->resolve('/switchcraft/notes.json')['status']);
    }

    #[Test]
    public function theResourcesFolderMustExist(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DemoServer(self::PUBLIC_DIR . '/no-such-folder');
    }
}
