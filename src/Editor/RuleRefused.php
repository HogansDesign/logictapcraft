<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Editor;

use InvalidArgumentException;

/**
 * A save or a delete RuleSaver refuses, writing nothing: what was asked, never a failure. It carries what a
 * controller answers with: the HTTP status the Rule Editor gives it (400 a rule or id that can't be read, 403
 * a delete in a reserved set, 404 no such rule, 409 a delete of an active rule, 422 a rule with problems to
 * fix), its message, an error_code where one is fixed (RESERVED), and the field errors (field => message).
 */
final class RuleRefused extends InvalidArgumentException
{
    /**
     * @param array<string, string> $errors field => why, for a rule with problems to fix; [] when none
     */
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly ?string $errorCode = null,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }

    /**
     * The Rule Editor's answer body for it: {error, error_code?, errors?}.
     *
     * @return array<string, mixed>
     */
    public function body(): array
    {
        return ['error' => $this->getMessage()]
            + ($this->errorCode !== null ? ['error_code' => $this->errorCode] : [])
            + ($this->errors !== [] ? ['errors' => $this->errors] : []);
    }
}
