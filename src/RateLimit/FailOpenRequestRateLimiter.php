<?php

declare(strict_types=1);

namespace App\RateLimit;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RateLimiter\PeekableRequestRateLimiterInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\RateLimiter\RateLimit;

/**
 * Decorates Symfony's login throttling limiters (security.login_throttling.{api,main}.limiter, see services.yaml) so
 * that a Redis outage does not fail every request (Task 021, ADR-0018).
 *
 * Why it is needed: login throttling listens to EVERY authentication of a firewall, the bearer-token requests of the
 * API included, and peeks at the limiter for each one, under a Redis lock. Found by ApiRateLimitFailOpenTest: with
 * Redis down every API call was a 500. With this decorator the limiter answers "allowed" and logs a warning.
 *
 * Trade-off (documented): during an outage, password guessing is not throttled. Passwords stay hashed (slow to check),
 * and the outage is visible in the logs.
 */
final class FailOpenRequestRateLimiter implements PeekableRequestRateLimiterInterface
{
    public function __construct(
        private readonly PeekableRequestRateLimiterInterface $inner,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function consume(Request $request): RateLimit
    {
        try {
            return $this->inner->consume($request);
        } catch (LockException|\RedisException $e) {
            return $this->allow($e);
        }
    }

    public function peek(Request $request): RateLimit
    {
        try {
            return $this->inner->peek($request);
        } catch (LockException|\RedisException $e) {
            return $this->allow($e);
        }
    }

    public function reset(Request $request): void
    {
        try {
            $this->inner->reset($request);
        } catch (LockException|\RedisException $e) {
            $this->logger->warning('Login throttling unavailable, reset skipped.', ['exception' => $e]);
        }
    }

    /** A full, untouched window: the login throttling listener then has nothing to check or reset. */
    private function allow(\Throwable $e): RateLimit
    {
        $this->logger->warning('Login throttling unavailable, request allowed (fail open).', ['exception' => $e]);

        return new RateLimit(1, new \DateTimeImmutable(), true, 1);
    }
}
