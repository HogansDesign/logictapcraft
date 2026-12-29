<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Controllers;

use LogicTapcraft\Access\AccessControlInterface;
use LogicTapcraft\Access\Gate;
use LogicTapcraft\Hits\RuleHitsInterface;
use LogicTapcraft\Hits\RuleHitsReportInterface;
use LogicTapcraft\Hits\StudentHitsInterface;
use LogicTapcraft\Logging\DebugGate;
use LogicTapcraft\Logging\RunLog;
use LogicTapcraft\Repositories\PracticeData;
use LogicTapcraft\Repositories\PracticeDataRepositoryInterface;
use LogicTapcraft\Repositories\StudentRulesInterface;
use LogicTapcraft\Services\DataSourceService;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use Throwable;

/**
 * The Practice Lane's routes, with no framework: the host routes {practice}/{action} here and sends back
 * what handle() returns, [status, body] as JSON. Everything is over the practice store and its data
 * sources, never the rules: give it the practice store's repositories, never the rules' own. Every route works on the
 * acting user's own rules, data and hits alone (StudentRulesInterface::forStudent()): no student sees or changes another's.
 *
 *   POST evaluate   EvaluationController: the active rules of the body's (type, area) in the practice
 *                   store, evaluated on the body's data_sources. It knows no data source of its own, so a
 *                   `load` entry can't be had and only the rules that read it drop out. Run it. Its answer
 *                   adds `log`: what the PHP engine logged on the run (RunLog), at the body's log_levels
 *                   (CRITICAL to INFO when absent; 422 for any other value), exactly as the host's logger
 *                   gets it, and `debug`, whether the config's debug is on: off, no DEBUG line and an
 *                   error its class alone
 *   GET sources, POST source   PracticeSourcesController: the Tapcraft Sources among the data sources given, listed,
 *                   and one's worked rules imported as copies with a sample of what it answers
 *   POST sandbox, sandbox_data, sandbox_evaluate, sandbox_transfer   PracticeSandboxController: worked rules to play with,
 *                   kept in the cache given, never in the practice store until the student transfers a copy
 *   GET|POST data   PracticeDataController: the acting user's data source, read or saved
 *   POST import     PracticeDataController: rules imported as copies (each in its _COPY set, at its end, never
 *                   replacing a rule), the values they read added to the user's data source
 *   POST reset      PracticeDataController: Reset All, every rule and the data source of the acting user deleted
 *   POST record_hits  HitsController: Run it's browser run, as the shipped transport sends it, recorded in the
 *                   practice store's hits (the recorder given, Services::practiceHits()); none given, 404 HITS_OFF
 *   any other       EditorController (rules, save, delete), as the editor's routes, with no change hook
 *
 * evaluate or record_hits asked any way but POST is 405, either not labelled application/json 415; the controllers
 * it hands on to answer their own.
 *
 * Example (any framework):
 *   $services = new Services($config, pdo: $connectMysql);   // the config's `practice` key names the practice store
 *   $controller = new PracticeController($services->practice(), $services->practiceData(), $services->access(fn() => $currentUser->email), $services->logger($logger),
 *       $services->practiceHits());   // the lane's runs recorded, when the config's hits.practice is on
 *   [$status, $body] = $controller->handle($_SERVER['REQUEST_METHOD'], $action, file_get_contents('php://input'), $_SERVER['CONTENT_TYPE'] ?? null);
 */
final class PracticeController
{
    /**
     * @param StudentRulesInterface $practice the practice store's rules, each student's kept apart
     * @param PracticeDataRepositoryInterface $data the practice store's data sources, one per user
     * @param AccessControlInterface $access who the editor records as having saved or deleted, and whether they may use the practice section
     * @param RuleHitsInterface|null $hits where each evaluate's run is recorded (Services::practiceHits()); null records nothing
     * @param DataSourceService|null $sources the host's registered data sources, for the Tapcraft Sources among them
     *        (PracticeSourcesController); null offers none
     * @param CacheInterface|null $sandbox where the lane's sandboxes are kept (PracticeSandboxController): a cache that outlives a
     *        request and that every server shares; null keeps none, and the worked rules are imported as copies instead
     */
    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly StudentRulesInterface $practice,
        private readonly PracticeDataRepositoryInterface $data,
        private readonly AccessControlInterface $access,
        LoggerInterface $logger,
        private readonly ?RuleHitsInterface $hits = null,
        private readonly ?DataSourceService $sources = null,
        private readonly ?CacheInterface $sandbox = null,
    ) {
        // Behind a gate (debug off unless the host's is on), as every class that logs; handed on as it is.
        $this->logger = DebugGate::gate($logger);
    }

    /** @return array{int, array<string, mixed>} */
    public function handle(string $method, string $action, string $body, ?string $contentType = null): array
    {
        // An access control that throws is answered as any failure, the cause in the server log.
        try {
            [$user, $refused] = Gate::check($this->access, AccessControlInterface::PRACTICE);
        } catch (Throwable $e) {
            $this->logger->error('LogicTapcraft practice request failed', ['method' => $method, 'action' => $action, 'exception' => $e]);
            return [500, ['error' => 'The practice request failed. The details are in the server log.'] + DebugGate::detail($this->logger, $e)];
        }
        if ($refused !== null) {
            return $refused;
        }
        // Everything here is the acting user's own: one no store can keep as a student is refused before anything is read.
        $problem = PracticeData::studentProblem($user);
        if ($problem !== null) {
            return [403, ['error' => $problem]];
        }
        $hits = $this->hits instanceof StudentHitsInterface ? $this->hits->forStudent($user) : $this->hits;
        // Run it's browser engine records its run as the shipped transport sends it (POST record_hits), in the practice
        // store's hits beside the PHP engine's: the ids are the practice store's. With no recorder it is 404 HITS_OFF.
        if ($action === 'record_hits') {
            if (strtoupper($method) !== 'POST') {
                return [405, ['error' => 'practice/record_hits is answered to POST only.', 'reason' => 'method_not_allowed']];
            }
            return (new HitsController($hits, $this->logger))->handle($body, $contentType);
        }
        if ($action === 'sources' || $action === 'source') {
            return (new PracticeSourcesController($this->practice, $this->data, $this->access, $this->logger, $this->sources, $this->sandbox !== null))->handle($method, $action, $body, $contentType);
        }
        if (str_starts_with($action, 'sandbox')) {
            return (new PracticeSandboxController($this->practice, $this->data, $this->access, $this->logger, $this->sources, $this->sandbox))->handle($method, $action, $body, $contentType);
        }
        if (in_array($action, ['data', 'import', 'reset'], true)) {
            return (new PracticeDataController($this->practice, $this->data, $this->access, $this->logger))->handle($method, $action, $body, $contentType);
        }
        if ($action !== 'evaluate') {
            return (new EditorController($this->practice->forStudent($user), $this->access, $this->logger, null, AccessControlInterface::PRACTICE,
                hitsReport: $hits instanceof RuleHitsReportInterface ? $hits : null))->handle($method, $action, $body, $contentType);
        }
        if (strtoupper($method) !== 'POST') {
            return [405, ['error' => 'practice/evaluate is answered to POST only.', 'reason' => 'method_not_allowed']];
        }
        if (!self::isJson($contentType)) {
            return [415, ['error' => 'Send the request as JSON: Content-Type: application/json.', 'reason' => 'not_json_request']];
        }
        // Run it shows what the PHP engine logged on its run: the lines kept at the levels the body asks for
        // (log_levels, RunLog's names; CRITICAL to INFO when absent), answered with the result as `log`.
        $asked = json_decode(trim($body), true);
        [$levels, $problem] = RunLog::levelsFrom(is_array($asked) && !array_is_list($asked) ? ($asked['log_levels'] ?? null) : null);
        if ($problem !== null) {
            return [422, ['success' => false, 'data' => null, 'error' => $problem, 'error_code' => 'VALIDATION_ERROR']];
        }
        $run = new RunLog($levels);
        $logger = DebugGate::gate($this->logger)->withRun($run);
        [$status, $answer] = (new EvaluationController($this->practice->forStudent($user), new DataSourceService($logger), $logger, hits: $hits))->handle($body);
        return [$status, $answer + ['log' => $run->lines(), 'debug' => DebugGate::on($logger)]];
    }

    /** Whether a Content-Type header names application/json (any case; parameters such as charset may follow). */
    private static function isJson(?string $contentType): bool
    {
        return $contentType !== null && strtolower(trim(explode(';', $contentType, 2)[0])) === 'application/json';
    }
}
