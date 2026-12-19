<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Demo;

use InvalidArgumentException;

/**
 * Serves the package's browser files for the stand-alone demo (PHP's built-in web server, through
 * bin/demo-router.php). It maps `/logictapcraft/<path>` to `public/<path>`, the same URLs a host
 * serves, so the demo page works unchanged in both places.
 *
 * Read-only by design: the demo saves nothing. Only files inside the public folder, and only the
 * listed file types, are ever served; anything else is a 404.
 */
final class DemoServer
{
    public const string PREFIX = '/logictapcraft/';
    public const string HOME = '/logictapcraft/demo/';

    /** @var array<string, string> extension => Content-Type */
    private const array TYPES = [
        'html' => 'text/html; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'ico' => 'image/x-icon',
    ];

    private string $root;

    /**
     * @param string $public the package's public/ folder
     */
    public function __construct(string $public)
    {
        $real = realpath($public);
        if ($real === false || !is_dir($real)) {
            throw new InvalidArgumentException("DemoServer: '$public' is not a folder.");
        }
        $this->root = $real;
    }

    /**
     * What to answer for a request URI.
     *
     * @return array{status: int, file?: string, type?: string, location?: string}
     */
    public function resolve(string $uri): array
    {
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path)) {
            return ['status' => 404];
        }
        $path = rawurldecode($path);

        if ($path === '/' || $path === '/logictapcraft' || $path === self::PREFIX) {
            return ['status' => 302, 'location' => self::HOME];
        }
        if (!str_starts_with($path, self::PREFIX) || str_contains($path, "\0")) {
            return ['status' => 404];
        }

        $relative = substr($path, strlen(self::PREFIX));
        // A folder named without its trailing slash (/logictapcraft/demo) is sent to it with one, so the
        // page's own relative links resolve inside it.
        $folder = $relative === '' ? false : realpath($this->root . DIRECTORY_SEPARATOR . $relative);
        if (!str_ends_with($relative, '/') && $folder !== false && is_dir($folder)
            && str_starts_with($folder . DIRECTORY_SEPARATOR, $this->root . DIRECTORY_SEPARATOR) && is_file($folder . DIRECTORY_SEPARATOR . 'index.html')) {
            $query = parse_url($uri, PHP_URL_QUERY);
            return ['status' => 302, 'location' => $path . '/' . (is_string($query) ? "?$query" : '')];
        }
        if ($relative === '' || str_ends_with($relative, '/')) {
            $relative .= 'index.html';
        }

        $file = realpath($this->root . DIRECTORY_SEPARATOR . $relative);
        if ($file === false || !is_file($file) || !str_starts_with($file, $this->root . DIRECTORY_SEPARATOR)) {
            return ['status' => 404];
        }

        $type = self::TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? null;
        if ($type === null) {
            return ['status' => 404];
        }

        return ['status' => 200, 'file' => $file, 'type' => $type];
    }

    /** Sends the answer for a request URI (used by the built-in server's router). */
    public function respond(string $uri): void
    {
        $answer = $this->resolve($uri);
        http_response_code($answer['status']);

        if (isset($answer['location'])) {
            header('Location: ' . $answer['location']);
            return;
        }
        if (!isset($answer['file'], $answer['type'])) {
            header('Content-Type: text/plain; charset=utf-8');
            echo "Not found\n";
            return;
        }

        header('Content-Type: ' . $answer['type']);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        readfile($answer['file']);
    }
}
