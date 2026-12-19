<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Controllers;

use Closure;
use LogicTapcraft\Access\AccessControlInterface;
use LogicTapcraft\Access\Gate;
use LogicTapcraft\Editor\ReservedSets;
use LogicTapcraft\Editor\RuleRefused;
use LogicTapcraft\Editor\RuleSaver;
use LogicTapcraft\Logging\DebugGate;
use LogicTapcraft\Models\Rule;
use LogicTapcraft\Repositories\RuleHistoryInterface;
use LogicTapcraft\Repositories\RuleRepositoryInterface;
use LogicTapcraft\Repositories\TapRulesCache;
use LogicTapcraft\Hits\RuleHitsReportInterface;
use LogicTapcraft\Config\LogicTapcraftConfig;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The Rule Editor's server side, with no framework: the host routes requests here and sends back what
 * handle() returns. LogicTapcraft has no login: every request first asks the host's access control
 * (AccessControlInterface) whether its user may use the section (rules, or practice for the Practice
 * Lane's store), and is refused with 403 otherwise (NO_USER when there is no user, USER_TOO_LONG when it is
 * longer than 255 characters, NOT_ALLOWED when the user may not); the user it answers is who each save records in updated_by.
 * A save and a delete are RuleSaver's: this controller reads the request, and answers with what it returns or
 * refuses (RuleRefused: its status and body).
 *
 *   GET  rules      every rule (editor form), the operator catalog, whether the store keeps each rule's
 *                   history (`history`: true for a RuleHistoryInterface store), whether its Tap Rules are
 *                   deployed (`deploy`: true when it was given the rule cache) and, for the rules section,
 *                   the reserved sets ({prefix, editable}), so the editor can caution before a save
 *   GET  operators  the operator catalog
 *   POST save       {"rule": {...}, "make_room"?: true} insert (no id) or update (its id); 422 with field
 *                   errors when invalid. Every (type, area) is kept numbered 1 … n with no gap
 *                   (RuleRepositoryInterface::place()): a rule that keeps its place keeps it; with
 *                   make_room (the editor's move) it takes the place typed and the rest move along;
 *                   without it, a place already taken is never refused, the rule goes to the end; a
 *                   place past the end is the end. `shifted` lists every other rule moved ({id, type,
 *                   area, from, to}). Its sub-rules are numbered in their order (5.1, 5.2, …), and
 *                   `renumbered` lists each change to what was sent ({field, from, to, message}; [] when none)
 *   POST history    {"id": N}: the rule's history, oldest first (RuleHistoryInterface::history(): its origin,
 *                   its revisions, the newest the rule as it stands), each entry {id, kind, rule}. A read:
 *                   it changes nothing, and a reserved set's history is read like any other. 404 for a rule
 *                   the store does not hold; 404 NO_HISTORY from a store that keeps none
 *   POST delete     {"id": N}; refused (409) while the rule is active: switch it off first. Its set
 *                   closes up (`shifted`). Every rule a save or a delete moves records the current user
 *                   and the time, its sub-rules renamed with it
 *   POST deploy     {"type": …, "area": …}: that tap's rules forgotten by the rule cache (TapRulesCache::deploy()),
 *                   so the next evaluation of it reads what is saved; {deployed: {type, area}}
 *   POST redeploy   every tap's rules forgotten by the rule cache (TapRulesCache::redeploy()); {redeployed: true}
 *   POST hits       {"days": N}: the store's rule hits over the last N days (RuleHitsReportInterface::report(), 1 to
 *                   3650 days); {hits: report}. A read. 404 NO_HITS when it was given no report (the config's hits
 *                   off); 400 for days that are not a whole number in range; 503 HITS_FAILED when the report could
 *                   not be read, its cause in the log
 *
 * A save or a delete never touches the rule cache: what is saved reaches the evaluations that read through
 * it when the author deploys it, or when its ttl runs out. Without the rule cache (the config's ruleCache
 * off), deploy and redeploy answer 404 NO_RULE_CACHE; a cache that fails answers 503 RULE_CACHE_FAILED, and
 * nothing is reported deployed. Deploying a reserved set is allowed: it changes no rule.
 *
 * The reserved sets (ReservedSets: a type or area that starts LTC_) are closed to the rules section unless
 * the config opens them: a save into one, or of a rule already in one, is refused 422 with its field errors,
 * a delete 403, both with error_code RESERVED. The practice section's store is the Practice Lane's own, and
 * its one set is written there as before.
 *
 * A POST is JSON: one whose Content-Type is not application/json (a charset may follow) is refused
 * with 415 before its body is read. Another site can make a browser send a text/plain POST without
 * asking first; one labelled application/json it cannot send without a CORS preflight.
 *
 * Example (any framework):
 *   $controller = new EditorController($services->rules(), $services->access(fn() => $currentUser->email), $services->logger($psrLogger), reserved: $services->reserved());
 *   [$status, $body] = $controller->handle($_SERVER['REQUEST_METHOD'], $action, file_get_contents('php://input'), $_SERVER['CONTENT_TYPE'] ?? null);
 *   http_response_code($status); header('Content-Type: application/json'); header('X-Content-Type-Options: nosniff'); echo json_encode($body);
 *
 * Pass the request body as its raw JSON text. A body decoded with json_decode(..., true) works too, but
 * it has already turned an empty {} inside a sub-rule or reaction into [], and that is what is saved.
 */
final class EditorController
{
    private readonly RuleSaver $saver;

    /** The host's logger behind the gate (DebugGate::gate()). */
    private readonly LoggerInterface $logger;

    /**
     * @param AccessControlInterface $access who is acting (written to updated_by), and whether they may use $section
     * @param LoggerInterface $logger receives every save and delete, and the details of a failed request (the
     *        response stays generic); pass a NullLogger to log nothing
     * @param (Closure(string $event, array<string, mixed> $rule, ?array<string, mixed> $previous): void)|null $onChange
     *        called after a save or delete with the rule and its state before the change (null for a new
     *        rule), for example to clear the host's rule cache for both the old and the new (type, area)
     * @param string $section the section asked for: rules (the Rule Editor), or practice (the Practice Lane's store)
     * @param ReservedSets|null $reserved the reserved sets, closed to the rules section unless opened
     *        (Services::reserved(), from the config); null is the shipped prefix, LTC_, closed
     * @param TapRulesCache|null $ruleCache the rule cache (Services::ruleCache()), for Deploy and Re-Deploy;
     *        null when the config's ruleCache is off: the editor then offers neither
     * @param RuleHitsReportInterface|null $hitsReport the store's rule hits (Services::ruleHitsReport()), for the
     *        report; null when the config has no hits
     */
    public function __construct(
        private readonly RuleRepositoryInterface $repository,
        private readonly AccessControlInterface $access,
        LoggerInterface $logger,
        ?Closure $onChange = null,
        private readonly string $section = AccessControlInterface::RULES,
        ?ReservedSets $reserved = null,
        private readonly ?TapRulesCache $ruleCache = null,
        private readonly ?RuleHitsReportInterface $hitsReport = null,
    ) {
        $this->logger = DebugGate::gate($logger);
        $this->saver = new RuleSaver($repository, $this->logger, $onChange, $section, $reserved);
    }

    /**
     * @param string|array<string, mixed> $input the raw JSON request body (best), or the body already
     *        decoded as arrays; empty for GET
     * @param string|null $contentType the request's Content-Type header, as sent; a POST without
     *        application/json is answered 415
     * @return array{0: int, 1: array<string, mixed>} [HTTP status, JSON body]
     */
    public function handle(string $method, string $action, string|array $input = [], ?string $contentType = null): array
    {
        // The access control is asked inside the try: one that throws is a failure like any other.
        try {
            [$user, $refused] = Gate::check($this->access, $this->section);
            if ($refused !== null) {
                return $refused;
            }
            if (strtoupper($method) === 'POST' && !self::isJson($contentType)) {
                return [415, ['error' => 'The editor accepts JSON only: send the request with Content-Type: application/json.']];
            }
            $stored = null;
            if (is_string($input)) {
                // Decoded twice: as arrays, for the checks; with objects kept, for what is stored, so an
                // empty {} the author wrote is saved as {} and not as [].
                $text = trim($input);
                $stored = $text === '' ? null : json_decode($text, false);
                // An object only: a list ([1]), a number or text is refused, as the docs say.
                if ($text !== '' && !$stored instanceof \stdClass) {
                    return [400, ['error' => 'The request body is not a JSON object.']];
                }
                $decoded = $text === '' ? [] : json_decode($text, true);
                $input = $decoded;
            }

            return match ([strtoupper($method), $action]) {
                ['GET', 'rules'] => [200, ['rules' => $this->repository->all(), 'operators' => $this->repository->operators(),
                    'history' => $this->repository instanceof RuleHistoryInterface, 'deploy' => $this->ruleCache !== null]
                    + ($this->saver->gated() ? ['reserved' => $this->saver->reserved()->toArray()] : [])],
                ['GET', 'operators'] => [200, ['operators' => $this->repository->operators()]],
                ['POST', 'save'] => $this->save($user, $input['rule'] ?? null, $stored->rule ?? null, ($input['make_room'] ?? false) === true),
                ['POST', 'history'] => $this->history($input['id'] ?? null),
                ['POST', 'delete'] => $this->delete($user, $input['id'] ?? null),
                ['POST', 'deploy'] => $this->deploy($user, true, $input['type'] ?? null, $input['area'] ?? null),
                ['POST', 'redeploy'] => $this->deploy($user, false),
                ['POST', 'hits'] => $this->hits($user, $input['days'] ?? null),
                default => [404, ['error' => "Unknown editor action: $method $action"]],
            };
        } catch (Throwable $e) {
            $this->logger->error('LogicTapcraft editor request failed', ['section' => $this->section, 'method' => $method, 'action' => $action, 'user' => $user ?? null, 'exception' => $e]);
            return [500, ['error' => 'The editor request failed. The details are in the server log.'] + DebugGate::detail($this->logger, $e)];
        }
    }

    /**
     * @param mixed $rule the rule decoded as arrays
     * @param mixed $asObjects the same rule decoded with its objects kept, when the body came as text
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function save(string $user, mixed $rule, mixed $asObjects, bool $makeRoom): array
    {
        try {
            return [200, $this->saver->save($rule, $asObjects instanceof \stdClass ? $asObjects : null, $user, $makeRoom)];
        } catch (RuleRefused $refused) {
            return [$refused->status, $refused->body()];
        }
    }

    /**
     * A rule's history, oldest first, for the editor to step through: a read, so nothing is gated but the section.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function history(mixed $id): array
    {
        if (!is_int($id) && !(is_string($id) && preg_match(Rule::DIGITS, $id) === 1)) {
            return [400, ['error' => 'Send {"id": N}.']];
        }
        if (!$this->repository instanceof RuleHistoryInterface) {
            return [404, ['error' => 'This rule store keeps no history.', 'error_code' => 'NO_HISTORY']];
        }
        if ($this->repository->find((int) $id) === null) {
            return [404, ['error' => "Rule $id does not exist."]];
        }

        return [200, ['history' => $this->repository->history((int) $id)]];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function delete(string $user, mixed $id): array
    {
        $number = RuleSaver::id($id);
        if ($number === null) {
            return [400, ['error' => 'Send {"id": N}.']];
        }
        try {
            return [200, $this->saver->delete($number, $user)];
        } catch (RuleRefused $refused) {
            return [$refused->status, $refused->body()];
        }
    }

    /**
     * The store's rule hits over the last days: a read, for the report.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function hits(string $user, mixed $days): array
    {
        if ($this->hitsReport === null) {
            return [404, ['error' => 'There are no rule hits to report: the config has no hits, so no run is recorded.', 'error_code' => 'NO_HITS']];
        }
        if (!is_int($days) || $days < 1 || $days > LogicTapcraftConfig::MOST_KEEP_DAYS) {
            return [400, ['error' => 'Send {"days": N}: whole days, 1 to ' . LogicTapcraftConfig::MOST_KEEP_DAYS . '.']];
        }
        try {
            return [200, ['hits' => $this->hitsReport->report($days)]];
        } catch (Throwable $e) {
            $this->logger->error('The rule hits could not be read for the report.', ['section' => $this->section, 'days' => $days, 'user' => $user, 'exception' => $e]);
            return [503, ['error' => 'The rule hits could not be read. The details are in the server log.', 'error_code' => 'HITS_FAILED'] + DebugGate::detail($this->logger, $e)];
        }
    }

    /**
     * Deploy (a type and an area: that tap's rules) or Re-Deploy (neither: every tap's rules): forgotten by the rule
     * cache, so the next evaluation reads what is saved.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function deploy(string $user, bool $one, mixed $type = null, mixed $area = null): array
    {
        if ($this->ruleCache === null) {
            return [404, ['error' => 'There is no rule cache to deploy from: the config\'s ruleCache is off, so every evaluation reads what is saved.', 'error_code' => 'NO_RULE_CACHE']];
        }
        if ($one && (!is_string($type) || !is_string($area))) {
            return [400, ['error' => 'Send {"type": …, "area": …}: the Tap Rules to deploy.']];
        }
        try {
            $one ? $this->ruleCache->deploy($type, $area) : $this->ruleCache->redeploy();
        } catch (Throwable $e) {
            $this->logger->error('The rule cache could not forget what was deployed.', ['section' => $this->section, 'type' => $one ? $type : null, 'area' => $one ? $area : null, 'user' => $user, 'exception' => $e]);
            return [503, ['error' => 'The rule cache could not be reached: nothing was deployed. The details are in the server log.', 'error_code' => 'RULE_CACHE_FAILED'] + DebugGate::detail($this->logger, $e)];
        }
        if ($one) {
            $this->logger->info('LogicTapcraft Tap Rules deployed.', ['section' => $this->section, 'type' => $type, 'area' => $area, 'user' => $user]);
            return [200, ['deployed' => ['type' => $type, 'area' => $area]]];
        }
        $this->logger->info('LogicTapcraft Tap Rules all deployed.', ['section' => $this->section, 'user' => $user]);
        return [200, ['redeployed' => true]];
    }

    /** Whether a Content-Type header names application/json (any case; parameters such as charset may follow). */
    private static function isJson(?string $contentType): bool
    {
        return $contentType !== null && strtolower(trim(explode(';', $contentType, 2)[0])) === 'application/json';
    }
}
