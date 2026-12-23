<?php

namespace Controller\Services;

use DateTime;
use Exception;
use Klein\Response;
use Predis\Client;
use Utils\Redis\RedisHandler;

/**
 * Standalone rate-limiter service.
 *
 * Encapsulates Redis-based fixed-window rate limiting using an
 * atomic counter (INCR) with TTL-based expiration, decoupled from
 * any controller or trait dependency.
 *
 * The counter is bucketed by key and expires on a minute-aligned
 * boundary plus one additional minute; this is not a true
 * sliding-window algorithm.
 */
class RateLimiterService
{
    private ?Client $redis = null;

    /**
     * @param Client|null $redis
     * @throws Exception
     */
    public function __construct(?Client $redis = null)
    {
        $this->redis = $redis ?? (new RedisHandler())->getConnection();
    }

    /**
     * Atomically increment the rate limit counter and check whether the limit has been exceeded.
     * Uses Redis INCR (atomic) to avoid TOCTOU race conditions.
     *
     * @param Response $response
     * @param string   $identifier  Stable, attacker-invariant identifier (email, IP). NEVER a secret.
     * @param string   $route       Static route pattern. NEVER include passwords, tokens, or secrets.
     * @param int      $maxRetries
     * @param int $weight What this call costs the window. Defaults to one, so a caller
     *                              that limits requests needs no change; a caller whose single
     *                              request does a variable amount of the thing being limited —
     *                              sending N emails, say — passes N so the budget is spent in the
     *                              units that matter rather than in calls.
     * @return Response|null  429 response if rate-limited, null if under limit.
     * @throws Exception
     */
    public function checkAndIncrement(Response $response, string $identifier, string $route, int $maxRetries = 10, int $weight = 1): ?Response
    {
        $key   = $this->getKey($identifier, $route);
        $redis = $this->getRedis();

        $current = $this->increment($identifier, $route, $weight);

        if ($current > $maxRetries) {
            $response->code(429);
            // PENALTY: reset ttl first, then report accurate Retry-After
            $redis->expire($key, $this->getTtl());
            $response->header("Retry-After", $redis->ttl($key));

            return $response;
        }

        return null;
    }

    /**
     * Adds $weight to the counter, opening the window on its first hit, and returns the new count.
     * No verdict: checkAndIncrement() adds the 429; a caller that spends the budget only on failures
     * pairs this with isLimited().
     *
     * @param string $identifier Stable, attacker-invariant identifier. NEVER a secret.
     * @param string $route      Static route pattern. NEVER include passwords, tokens, or secrets.
     * @throws Exception
     */
    public function increment(string $identifier, string $route, int $weight): int
    {
        $key = $this->getKey($identifier, $route);
        $redis = $this->getRedis();

        $weight = max(1, $weight);
        $current = $redis->incrby($key, $weight);

        // the counter rises monotonically, so only the first call of a window can come back
        // holding exactly what it just added
        if ($current === $weight) {
            $redis->expire($key, $this->getTtl());
        }

        return $current;
    }

    /**
     * Whether the counter has reached $maxRetries, without adding to it. For a caller that spends
     * the budget only on failures: it checks first, and calls increment() once one happens.
     *
     * @param string $identifier Stable, attacker-invariant identifier. NEVER a secret.
     * @param string $route      Static route pattern. NEVER include passwords, tokens, or secrets.
     * @throws Exception
     */
    public function isLimited(string $identifier, string $route, int $maxRetries): bool
    {
        // Redis returns the counter as a string, or null when there is none; PHP compares either with
        // an int the same way, so the cast only documents it.
        // @infection-ignore CastInt
        return (int)$this->getRedis()->get($this->getKey($identifier, $route)) >= $maxRetries;
    }

    /**
     * @return Client
     * @throws Exception
     */
    private function getRedis(): Client
    {
        if ($this->redis === null) {
            $this->redis = (new RedisHandler())->getConnection();
        }

        return $this->redis;
    }

    private function getKey(string $identifier, string $route): string
    {
        return md5($identifier . $route);
    }

    /**
     * Returns the end of the current minute + 1 minute (in seconds).
     *
     * Example: 12:30:46 → returns 14 + 60 = 74
     */
    private function getTtl(): int
    {
        $date = new DateTime();
        $ttl = 60 - (int)$date->format("s");

        return 60 + $ttl;
    }
}

