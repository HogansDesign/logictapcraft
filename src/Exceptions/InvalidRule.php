<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Exceptions;

use Exception;

/** A row that is not a valid rule, refused by Models\Rule with the message both ports share. */
final class InvalidRule extends Exception implements LogicTapcraftException
{
}
