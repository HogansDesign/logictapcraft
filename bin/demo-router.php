<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

/*
 * The LogicTapcraft demo, served by PHP's built-in web server. From a project that installed the package:
 *
 *   php -S 127.0.0.1:8787 vendor/hogansdesign/logictapcraft/bin/demo-router.php
 *
 * then open http://127.0.0.1:8787/logictapcraft/demo/. Bind to 127.0.0.1 only. Every request goes through
 * LogicTapcraft\Demo\DemoServer, which serves the package's public/ files read-only; the demo saves
 * nothing.
 *
 * The only file loaded is Composer's autoloader: the project's (package installed) or the package's own
 * (developing the package).
 */

// Installed as a dependency: the project's autoloader. Developing the package: its own. Each path is
// written out, so the convention check can see that nothing else is ever loaded.
if (is_file(__DIR__ . '/../../../autoload.php')) {
    require_once __DIR__ . '/../../../autoload.php';
} else {
    require_once __DIR__ . '/../vendor/autoload.php';
}

(new LogicTapcraft\Demo\DemoServer(__DIR__ . '/../public'))->respond($_SERVER['REQUEST_URI'] ?? '/');
