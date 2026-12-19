<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A data source couldn't answer: the one exception DataSourceService::load() throws, and the one a
 * DataSourceInterface implementation's fetch() may throw. A source uses the factory for its case:
 *
 * | Factory                       | reason              | When                                                    | HTTP |
 * |-------------------------------|---------------------|---------------------------------------------------------|------|
 * | notAuthorized($name, $why)    | not_authorized      | the source does not trust this request (from validate())| 403  |
 * | noRecord($name, $why)         | no_record           | nothing exists for this request (no file, no record)    | 404  |
 * | invalidDataFormat($name, $why)| invalid_data_format | the system answered something that can't be made JSON   | 502  |
 * | fetchFailed($name, $cause)    | fetch_failed        | the system behind the source failed (connection, timeout)| 502  |
 *
 * notFound, alreadyRegistered and invalidCriteria are DataSourceService's own. $why is shown to the
 * caller: write it as a plain sentence with nothing internal in it. A cause that may hold internals
 * goes to fetchFailed, which keeps it off the message.
 */
final class DataSourceException extends RuntimeException implements LogicTapcraftException
{
    /**
     * Every reason a DataSourceException carries, one per factory: the error_code of a refusal
     * DataSourceController answers, which the JS engine's DataLoader reads as LogicTapcraft's own text
     * (the JS engine's SOURCE_REASONS lists the same reasons, in the same order).
     */
    public const array REASONS = ['not_found', 'already_registered', 'invalid_criteria', 'fetch_failed', 'invalid_data_format', 'not_authorized', 'no_record'];

    /** @param list<string> $errors */
    private function __construct(string $message, public readonly string $reason, public readonly array $errors = [], ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function notFound(string $name): self
    {
        return new self("There is no data source named \"$name\".", 'not_found');
    }

    public static function alreadyRegistered(string $name): self
    {
        return new self("A data source named \"$name\" is already registered.", 'already_registered');
    }

    /** @param list<string> $errors */
    public static function invalidCriteria(string $name, array $errors): self
    {
        return new self("The request to \"$name\" is not valid: " . implode(' ', $errors), 'invalid_criteria', $errors);
    }

    public static function fetchFailed(string $name, Throwable $previous): self
    {
        // The cause can carry a host's internals (a connection string, an SQL error): it stays on the
        // exception (getPrevious()) and in the log, never in the message a caller is shown.
        return new self("The data source \"$name\" could not be read; the cause is in the server log.", 'fetch_failed', [], $previous);
    }

    /** @param list<string> $errors what is wrong, each a plain sentence (JsonData's problem, for an answer that is not JSON) */
    public static function invalidDataFormat(string $name, string $why, array $errors = []): self
    {
        return new self("The data source \"$name\" answered in the wrong form: $why", 'invalid_data_format', $errors);
    }

    /**
     * Why the source could not be had, as a rule that reads it reports it: the reason, what was wrong
     * (for invalid_criteria and invalid_data_format), and the criteria it was asked with.
     *
     * @param array<string, mixed> $criteria
     * @return array{reason: string, detail: ?string, criteria: array<string, mixed>}
     */
    public function unavailable(array $criteria): array
    {
        return ['reason' => $this->reason, 'detail' => $this->errors === [] ? null : implode(' ', $this->errors), 'criteria' => $criteria];
    }

    /** The source does not trust this request: this caller may not have this record. $why is shown to the caller. */
    public static function notAuthorized(string $name, string $why): self
    {
        return new self("The data source \"$name\" will not answer this request: $why", 'not_authorized', [$why]);
    }

    public static function noRecord(string $name, string $why): self
    {
        return new self("The data source \"$name\" has nothing for this request: $why", 'no_record');
    }

    /** The HTTP status for this failure, for a host answering a data-source request (POST /data-source/{name}). */
    public function httpStatus(): int
    {
        return match ($this->reason) {
            'not_authorized' => 403,
            'not_found', 'no_record' => 404,
            'invalid_criteria' => 422,
            'already_registered' => 500,
            default => 502,
        };
    }
}
