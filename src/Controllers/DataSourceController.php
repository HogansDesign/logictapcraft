<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Controllers;

use LogicTapcraft\Exceptions\DataSourceException;
use LogicTapcraft\Logging\DebugGate;
use LogicTapcraft\Services\DataSourceService;
use LogicTapcraft\Services\JsonData;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * POST /data-source/{name}: one data source's data, for the JS engine's DataLoader, answered by
 * DataSourceService over the sources the host registers. The body is the request's criteria
 * ({"foreign_key": "copperleaf"}). The host's route checks who is asking first.
 *
 * The answer is the standard envelope {success, data, error, error_code}. A refusal is only ever a
 * DataSourceException's: its message as `error` (text written to be shown), its reason as `error_code`
 * (one of DataSourceException::REASONS), its httpStatus(). Anything else that fails is answered as
 * fetch_failed, with that factory's fixed text, the cause sent only to the log. So the browser can read
 * a refusal with a known reason as LogicTapcraft's own text.
 */
final class DataSourceController
{
    /** The host's logger behind the gate (DebugGate::gate()). */
    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly DataSourceService $dataSources,
        LoggerInterface $logger,
    ) {
        $this->logger = DebugGate::gate($logger);
    }

    /**
     * @param string $name the data source asked for (the route's {name})
     * @param string|array<string, mixed> $input the criteria: the raw JSON text of an object, or decoded
     * @return array{int, array{success: bool, data: mixed, error: ?string, error_code: ?string}} HTTP status, envelope
     */
    public function handle(string $name, string|array $input): array
    {
        try {
            return [200, self::envelope($this->dataSources->load($name, self::criteria($name, $input)))];
        } catch (DataSourceException $e) {
            // A refusal is an answer (not_authorized, no_record, …); a source that failed is logged, its
            // cause with it: whole with debug on, its class alone with debug off.
            if ($e->reason === 'fetch_failed') {
                $this->logger->error('A data source could not be read; it is answered fetch_failed.', ['source' => $name, 'exception' => $e]);
            }
            return self::refused($e);
        } catch (Throwable $e) {
            $this->logger->error('A data source request failed outside its source; it is answered fetch_failed.', ['source' => $name, 'exception' => $e]);
            return self::refused(DataSourceException::fetchFailed($name, $e));
        }
    }

    /**
     * @param string|array<string, mixed> $input
     * @return array<string, mixed>
     * @throws DataSourceException invalid_criteria, when the text is not a JSON object, or holds what JSON
     *         can't carry (1e400 reads as INF), as DataLoader.fetch() in the JS engine refuses it
     */
    private static function criteria(string $name, string|array $input): array
    {
        if (is_array($input)) {
            $criteria = $input;
        } else {
            $text = trim($input);
            $criteria = $text === '' ? [] : json_decode($text, true);
            if (!is_array($criteria) || ($criteria !== [] && array_is_list($criteria))) {
                throw DataSourceException::invalidCriteria($name, ['The request body is not a JSON object.']);
            }
        }
        $problem = JsonData::problem($criteria, 'criteria');
        if ($problem !== null) {
            throw DataSourceException::invalidCriteria($name, ["$problem."]);
        }
        return $criteria;
    }

    /**
     * The refusal's envelope, with its detail: what was wrong in the refusal's own words (the source's $why for
     * not_authorized, the problems for invalid_criteria and invalid_data_format), or null. A rule that reads the
     * source reports that detail in engine_error, in either port: the JS DataLoader takes it from here.
     *
     * @return array{int, array{success: bool, data: mixed, error: ?string, error_code: ?string, detail: ?string}}
     */
    private static function refused(DataSourceException $e): array
    {
        return [$e->httpStatus(), self::envelope(null, $e->getMessage(), $e->reason) + ['detail' => $e->unavailable([])['detail']]];
    }

    /** @return array{success: bool, data: mixed, error: ?string, error_code: ?string} */
    private static function envelope(mixed $data, ?string $error = null, ?string $code = null): array
    {
        return ['success' => $error === null, 'data' => $data, 'error' => $error, 'error_code' => $code];
    }
}
