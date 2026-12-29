<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Access;

/**
 * STARTER CODE: who is acting, and which of the shipped sections they may use. LogicTapcraft has no login,
 * password or session and never decides who someone is: this is the seam where a host plugs in the
 * access control it already runs. Wire user() to the host's signed-in user and allows() to its own ACL
 * source (its roles table, its directory, its framework's gates); tune both to that source.
 *
 * A user is any non-empty text the host chooses (an email address, a login, an id): it is what a save
 * records in updated_by, and is never checked for a form.
 *
 * Each section of the shipped starter code asks allows() before it does anything:
 *
 * | Section  | Asked by                                                        |
 * |----------|-----------------------------------------------------------------|
 * | demo     | Backend\Routes, for what a page that runs rules asks: evaluation, its Tap Rules, its data sources, its hits |
 * | practice | PracticeController, PracticeDataController, PracticeSourcesController, PracticeSandboxController (the Practice Lane) |
 * | rules    | EditorController, RuleApiController (the Rule Editor, rule administration) |
 *
 * A host may add sections of its own (its admin pages, its tools) and ask the same.
 * ConfiguredAccessControl is the ready-made one, hard-coded from the config only to show how and where.
 */
interface AccessControlInterface
{
    public const string DEMO = 'demo';
    public const string PRACTICE = 'practice';
    public const string RULES = 'rules';

    /** Who is acting on this request: the host's signed-in user, as text; '' when there is none. */
    public function user(): string;

    /** Whether $user may use $section. A user or a section it does not know is refused. */
    public function allows(string $user, string $section): bool;
}
