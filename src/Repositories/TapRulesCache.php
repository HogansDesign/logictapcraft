<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Repositories;

use InvalidArgumentException;
use RuntimeException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;
use stdClass;
use LogicTapcraft\DataSources\MemoryCache;
use LogicTapcraft\Logging\DebugGate;
use Throwable;

/**
 * The rule cache: a RuleSourceInterface in front of the rule store, each tap's rules kept in the host's PSR-16
 * cache under its own key for the config's ttl. An evaluation reads a set from the cache first; a set the
 * cache does not hold (never read, run out, evicted) is read from the store, kept, and answered. Built by
 * Services::ruleCache() when the config's ruleCache switches it on.
 *
 * The rule author decides when a saved rule reaches the evaluations that read through it:
 *
 * | Event                                   | What follows                                                   |
 * |-----------------------------------------|----------------------------------------------------------------|
 * | A save or delete (editor, rule API)     | nothing here: the set kept is served until it is deployed or its ttl runs out |
 * | Deploy (the editor's, on a rule)        | deploy(): its set (type, area) given a new token; the next evaluation reads the store |
 * | Re-Deploy (the editor's, at its top)    | redeploy(): every set forgotten                                |
 * | The ttl runs out                        | the set is read from the store again                           |
 *
 * Every set's key holds the cache's generation (a key of its own, kept with no ttl) and the set's own token (another,
 * kept for the ttl, so a name asked for once leaves nothing behind; one that runs out is replaced by a new one, never
 * by one used before, so the set is read from the store again):
 * redeploy() writes a new generation, so every set kept before it is never read again and runs out by its ttl;
 * deploy() writes the set a new token, so the set kept before it is never read again. An evaluation reads both
 * before it reads the store, so one that read the store before a Deploy keeps what it read under the old token,
 * where no evaluation looks: deleting the set instead would let that late write serve the old rules for its whole
 * ttl. PSR-16 deletes no key by its prefix, and clear() would empty whatever else the host keeps in the same cache.
 *
 * After a Deploy or a Re-Deploy (or a set's ttl), the evaluations in flight that miss each read the store once and keep
 * what they read: PSR-16 has no add-if-absent to let one fill the set while the others wait, and serving the
 * old set meanwhile would break Deploy's promise (the next evaluation reads what is saved). Each miss is one
 * read of one set.
 *
 * The rows are kept as PHP's serialize() writes them, read back allowing stdClass alone, so a set reads from
 * the cache exactly as from the store ({} stays {}). A cache that fails, or holds something unreadable, never
 * fails an evaluation: the set is read from the store, and a WARNING logged. deploy() and redeploy() throw
 * when the cache fails: a deploy that did not happen is never reported as done.
 */
final class TapRulesCache implements RuleSourceInterface
{
    /** The prefix of every key a tap's rules are kept under; the data sources' answers are kept under their own. */
    public const string PREFIX = 'ltc_rules_';

    /** The key the generation is kept under. */
    public const string GENERATION = 'ltc_rules_generation';

    /** The prefix of the key each set's token is kept under. */
    public const string TOKEN = 'ltc_rules_set_';

    /** The host's logger behind the gate (DebugGate::gate()). */
    private readonly LoggerInterface $logger;

    /**
     * @param CacheInterface $cache the host's PSR-16 cache, shared by every server that evaluates; a cache
     *        that lasts one request (MemoryCache) is refused: nothing kept there outlives the request, so
     *        there would be nothing to deploy
     * @param int $ttl seconds a set is kept, 1 or more (the config's ruleCache.ttl)
     */
    public function __construct(
        private readonly RuleSourceInterface $source,
        private readonly CacheInterface $cache,
        private readonly int $ttl,
        ?LoggerInterface $logger = null,
    ) {
        if ($cache instanceof MemoryCache) {
            throw new InvalidArgumentException('The rule cache needs a cache that outlives a request, shared by every server that evaluates (your PSR-16 cache): a MemoryCache forgets every set when the request ends');
        }
        if ($ttl < 1) {
            throw new InvalidArgumentException("The rule cache's ttl is whole seconds, 1 or more: given $ttl");
        }
        $this->logger = DebugGate::gate($logger ?? new NullLogger());
    }

    /**
     * The key (type, area) is kept under in a generation, at its token: the prefix, the generation, the token and a
     * hash, so any type and area make a key every PSR-16 cache accepts (at most 64 of A-Z, a-z, 0-9, _ and .).
     */
    public static function key(string $generation, string $token, string $type, string $area): string
    {
        return self::PREFIX . $generation . $token . '_' . self::hash($type, $area);
    }

    /** The key the token of (type, area) is kept under. */
    public static function tokenKey(string $type, string $area): string
    {
        return self::TOKEN . self::hash($type, $area);
    }

    /** A set's name as 32 hex digits: no two sets share one, and every key stays within PSR-16's 64. */
    private static function hash(string $type, string $area): string
    {
        return substr(sha1(json_encode([$type, $area], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)), 0, 32);
    }

    public function tapRules(string $type, string $area): array
    {
        $context = ['type' => $type, 'area' => $area];
        try {
            $tokenKey = self::tokenKey($type, $area);
            $kept = $this->cache->getMultiple([self::GENERATION, $tokenKey]);
            $kept = is_array($kept) ? $kept : iterator_to_array($kept);
            $key = self::key($this->kept(self::GENERATION, $kept[self::GENERATION] ?? null), $this->kept($tokenKey, $kept[$tokenKey] ?? null), $type, $area);
            $raw = $this->cache->get($key);
        } catch (Throwable $e) {
            $this->logger->warning('The rule cache could not be read; the Tap Rules are read from the store.', $context + ['exception' => $e]);
            return $this->source->tapRules($type, $area);
        }
        if ($raw !== null) {
            // Silenced: text that is not serialize()'s raises a notice; it is answered false, and read from the store.
            $rows = is_string($raw) ? @unserialize($raw, ['allowed_classes' => [stdClass::class]]) : false;
            if (is_array($rows) && array_is_list($rows) && self::readable($rows)) {
                $this->logger->debug('Tap Rules read from the rule cache.', $context + ['rules' => count($rows)]);
                return $rows;
            }
            $this->logger->warning('The rule cache held something unreadable for a tap\'s rules; they are read from the store again.', $context);
        }
        $rows = $this->source->tapRules($type, $area);
        try {
            if (!$this->cache->set($key, serialize($rows), $this->ttl)) {
                throw new RuntimeException('the cache answered false');
            }
            $this->logger->debug('Tap Rules read from the store and kept in the rule cache.', $context + ['rules' => count($rows), 'ttl' => $this->ttl]);
        } catch (Throwable $e) {
            $this->logger->warning('The rule cache could not keep a tap\'s rules; the next evaluation reads the store again.', $context + ['exception' => $e]);
        }
        return $rows;
    }

    /**
     * Deploy: one tap's rules (type, area) given a new token, so the next evaluation of it reads what is saved, and
     * what an evaluation in flight read before it is kept where none looks.
     *
     * @throws Throwable when the cache fails: the set may still be served as it was kept
     */
    public function deploy(string $type, string $area): void
    {
        if (!$this->cache->set(self::tokenKey($type, $area), self::newToken(), $this->ttl)) {
            throw new RuntimeException('The rule cache did not forget the Tap Rules: the cache answered false');
        }
    }

    /**
     * Re-Deploy: every tap's rules forgotten, so each one's next evaluation reads what is saved. A new
     * generation is written; the sets kept under the old one are never read again and run out by their ttl.
     *
     * @throws Throwable when the cache fails: the sets may still be served as they were kept
     */
    public function redeploy(): void
    {
        if (!$this->cache->set(self::GENERATION, self::newToken(), null)) {
            throw new RuntimeException('The rule cache did not start a new generation: the cache answered false');
        }
    }

    /**
     * The generation or a set's token, as $value read it from the cache; a new one written when none is kept (or
     * one that isn't one), then read back: two servers starting cold may each write one, and each goes on with
     * the one the cache kept, so they keep a set under one key, never each under its own.
     */
    private function kept(string $key, mixed $value): string
    {
        if (self::isToken($value)) {
            return $value;
        }
        $token = self::newToken();
        $this->cache->set($key, $token, $key === self::GENERATION ? null : $this->ttl);
        $kept = $this->cache->get($key);
        return self::isToken($kept) ? $kept : $token;
    }

    /** A generation or a token: 8 hex digits. */
    private static function newToken(): string
    {
        return bin2hex(random_bytes(4));
    }

    /** Whether $value is a generation or a token. */
    private static function isToken(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}$/D', $value) === 1;
    }

    /**
     * Whether a value read back is made of arrays, scalars and stdClass alone: unserialize() turns a class it
     * is not allowed into __PHP_Incomplete_Class rather than refusing it, so every object is looked at.
     */
    private static function readable(mixed $value): bool
    {
        if (is_object($value)) {
            if ($value::class !== stdClass::class) {
                return false;
            }
            $value = get_object_vars($value);
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (!self::readable($item)) {
                    return false;
                }
            }
        }
        return true;
    }
}
