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
use LogicTapcraft\Repositories\RuleRepositoryInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Rule administration over HTTP, with no framework: the host routes {prefix}/{path} here and sends back
 * what handle() returns, [status, body] as JSON. Every answer is the API's envelope,
 * {success, data, error, error_code}. A save and a delete are the Rule Editor's own (RuleSaver, as
 * EditorController saves): the same checks, the same numbering of each set 1 … n, the same user and change
 * hook, so a rule saved here is held to exactly what one saved in the editor is. The access control is
 * asked once by each handle(). LogicTapcraft has no login: mount it behind the
 * host's own access control.
 *
 *   GET    rules                 every rule, in editor form, ordered by type, area and sequence
 *   GET    rules?type=&area=     one tap's rules: its ACTIVE rules, matched exactly, in sequence order ([] when none)
 *   GET    rule/{id}             one rule
 *   POST   rule                  the rule as the body: no id inserts, an id updates. A place already taken
 *                                sends it to the end of its set (no make_room); data is {rule, shifted, renumbered}
 *   DELETE rule/{id}             refused while the rule is active; its set closes up. data is {deleted: its id, shifted}
 *   GET    operators             the operator catalog
 *   GET    health                {status: "ok", rules, active}: the store answers, and what it holds
 *
 * | error_code       | status | when |
 * |------------------|--------|------|
 * | VALIDATION_ERROR | 422    | the rule is refused (data.errors keyed by field, as the editor shows them), or a query is half given |
 * | BAD_REQUEST      | 400    | an id that isn't a whole number of 1 or more; a body that isn't a JSON object |
 * | NOT_JSON         | 415    | a POST not labelled Content-Type: application/json |
 * | NO_USER          | 403    | any request when the host supplied no user (updated_by): there is no fallback |
 * | USER_TOO_LONG    | 403    | any request when the host supplied a user longer than 255 characters (updated_by) |
 * | NOT_ALLOWED      | 403    | any request from a user the access control does not let use the rules section |
 * | NOT_FOUND        | 404    | no such rule; no such path |
 * | RULE_ACTIVE      | 409    | a delete of an active rule: switch it off first |
 * | RESERVED         | 422, 403 | a save into a reserved set, or of a rule in one (422, data.errors), or its delete (403): a type or area that starts LTC_, unless the config opens them |
 * | FAILED           | 500    | anything else; the details go to the host's PSR-3 logger, never the answer |
 *
 * Example (any framework):
 *   $api = new RuleApiController($services->rules(), $services->access(fn() => $currentUser->email), $services->logger($logger), $onChange, $services->reserved());
 *   [$status, $body] = $api->handle($_SERVER['REQUEST_METHOD'], $path, file_get_contents('php://input'), $_SERVER['CONTENT_TYPE'] ?? null, $_GET);
 */
final class RuleApiController
{
    private readonly RuleSaver $saver;

    /** The host's logger behind the gate (DebugGate::gate()). */
    private readonly LoggerInterface $logger;

    /**
     * @param AccessControlInterface $access who is acting (updated_by), and whether they may use the rules section
     * @param LoggerInterface $logger as the editor's: every save and delete, and the details of a failed request;
     *        pass a NullLogger to log nothing
     * @param (Closure(string, array<string, mixed>, ?array<string, mixed>): void)|null $onChange as the
     *        editor's: called after a save or delete, for example to clear the host's rule cache
     * @param ReservedSets|null $reserved as the editor's: the reserved sets (Services::reserved()); null is LTC_, closed
     */
    public function __construct(
        private readonly RuleRepositoryInterface $repository,
        private readonly AccessControlInterface $access,
        LoggerInterface $logger,
        ?Closure $onChange = null,
        ?ReservedSets $reserved = null,
    ) {
        $this->logger = DebugGate::gate($logger);
        $this->saver = new RuleSaver($repository, $this->logger, $onChange, AccessControlInterface::RULES, $reserved);
    }

    /**
     * @param string $path the route below the host's prefix: "rules", "rule/7", "operators"
     * @param string $body the raw JSON request body; empty for GET and DELETE
     * @param array<string, mixed> $query the request's query (type and area for one tap's rules)
     * @return array{int, array{success: bool, data: mixed, error: ?string, error_code: ?string}}
     */
    public function handle(string $method, string $path, string $body = '', ?string $contentType = null, array $query = []): array
    {
        // The access control is asked inside the try: one that throws is a failure like any other.
        try {
            [$user, $refused] = Gate::check($this->access, AccessControlInterface::RULES);
            if ($refused !== null) {
                return self::fromGate($refused);
            }
            $method = strtoupper($method);
            $parts = explode('/', trim($path, '/'), 2);
            return match ([$method, $parts[0], count($parts)]) {
                ['GET', 'rules', 1] => $this->rules($query),
                ['GET', 'rule', 2] => $this->one($parts[1]),
                ['POST', 'rule', 1] => $this->save($user, $body, $contentType),
                ['DELETE', 'rule', 2] => $this->delete($user, $parts[1]),
                ['GET', 'operators', 1] => self::ok($this->repository->operators()),
                ['GET', 'health', 1] => $this->health(),
                default => self::refused(404, "No such route: $method $path.", 'NOT_FOUND'),
            };
        } catch (Throwable $e) {
            $this->logger->error('LogicTapcraft rule API request failed', ['method' => $method, 'path' => $path, 'exception' => $e]);
            return self::refused(500, 'The request failed. The details are in the server log.', 'FAILED');
        }
    }

    /** Every rule, or one tap's rules (type and area, both, matched exactly): its active rules. */
    private function rules(array $query): array
    {
        $type = $query['type'] ?? null;
        $area = $query['area'] ?? null;
        if ($type === null && $area === null) {
            return self::ok($this->repository->all());
        }
        if (!is_string($type) || !is_string($area) || $type === '' || $area === '') {
            return self::refused(422, 'A tap\'s rules are named by both its type and its area: ?type=…&area=….', 'VALIDATION_ERROR');
        }
        return self::ok($this->repository->tapRules($type, $area));
    }

    private function one(string $id): array
    {
        $number = self::id($id);
        if ($number === null) {
            return self::refused(400, "Not a rule id: $id. An id is a whole number of 1 or more.", 'BAD_REQUEST');
        }
        $rule = $this->repository->find($number);
        return $rule === null ? self::refused(404, "There is no rule $number.", 'NOT_FOUND') : self::ok($rule);
    }

    /** The body is the rule; saved as the editor's own form saves it without a move. */
    private function save(string $user, string $body, ?string $contentType): array
    {
        if (!self::isJson($contentType)) {
            return self::refused(415, 'Send the rule as JSON: Content-Type: application/json.', 'NOT_JSON');
        }
        $text = trim($body);
        $asObjects = json_decode($text, false);
        if (!$asObjects instanceof \stdClass) {
            return self::refused(400, 'The request body is not a JSON object: send the rule itself.', 'BAD_REQUEST');
        }
        // Decoded twice, as the editor's body is: as arrays, for the checks; with its objects kept, so an empty
        // {} the author wrote is stored as {}.
        try {
            return self::ok($this->saver->save(json_decode($text, true), $asObjects, $user));
        } catch (RuleRefused $refused) {
            return self::fromRefusal($refused);
        }
    }

    private function delete(string $user, string $id): array
    {
        $number = self::id($id);
        if ($number === null) {
            return self::refused(400, "Not a rule id: $id. An id is a whole number of 1 or more.", 'BAD_REQUEST');
        }
        try {
            return self::ok($this->saver->delete($number, $user));
        } catch (RuleRefused $refused) {
            return self::fromRefusal($refused);
        }
    }

    private function health(): array
    {
        // Counted by the store: a monitor polling health never reads every rule.
        return self::ok(['status' => 'ok'] + $this->repository->counts());
    }

    /**
     * The access control's refusal (Gate::check()) in the envelope: its error and its code.
     *
     * @param array{int, array<string, mixed>} $answer
     */
    private static function fromGate(array $answer): array
    {
        [$status, $body] = $answer;
        return [$status, ['success' => false, 'data' => null, 'error' => (string) ($body['error'] ?? 'The request was refused.'), 'error_code' => (string) ($body['error_code'] ?? 'FAILED')]];
    }

    /** A save or a delete refused, in the envelope: its error, coded by its own code or its status, its field errors the data. */
    private static function fromRefusal(RuleRefused $refused): array
    {
        $code = $refused->errorCode ?? match ($refused->status) {
            422 => 'VALIDATION_ERROR',
            400 => 'BAD_REQUEST',
            404 => 'NOT_FOUND',
            409 => 'RULE_ACTIVE',
            default => 'FAILED',
        };
        $data = $refused->errors !== [] ? ['errors' => $refused->errors] : null;
        return [$refused->status, ['success' => false, 'data' => $data, 'error' => $refused->getMessage(), 'error_code' => $code]];
    }

    /** An id as a whole number of 1 or more, from its digits (RuleSaver::id(), as the editor reads one); null for anything else. */
    private static function id(string $id): ?int
    {
        return RuleSaver::id($id);
    }

    private static function ok(mixed $data): array
    {
        return [200, ['success' => true, 'data' => $data, 'error' => null, 'error_code' => null]];
    }

    private static function refused(int $status, string $error, string $code): array
    {
        return [$status, ['success' => false, 'data' => null, 'error' => $error, 'error_code' => $code]];
    }

    /** Whether a Content-Type header names application/json (any case; parameters such as charset may follow). */
    private static function isJson(?string $contentType): bool
    {
        return $contentType !== null && strtolower(trim(explode(';', $contentType, 2)[0])) === 'application/json';
    }
}
