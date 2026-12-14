<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Cache\Adapter\RedisAdapter;

/**
 * Redis-backed tests (group "redis", Task 021) run against the Redis of REDIS_URL. Without a reachable Redis they are
 * skipped locally and fail in CI (REQUIRE_REDIS_TESTS=1).
 */
trait RequiresRedis
{
    private static function redisUrl(): string
    {
        $url = $_SERVER['REDIS_URL'] ?? $_ENV['REDIS_URL'] ?? null;

        // Database 1, like the test environment's pools: never the development data in database 0.
        return (\is_string($url) ? $url : 'redis://127.0.0.1:6379').'/1';
    }

    private static function redisOrSkip(): \Redis
    {
        try {
            $redis = RedisAdapter::createConnection(self::redisUrl(), ['timeout' => 1]);
            \assert($redis instanceof \Redis);
            $redis->ping();

            return $redis;
        } catch (\Throwable $e) {
            if ('1' === ($_SERVER['REQUIRE_REDIS_TESTS'] ?? getenv('REQUIRE_REDIS_TESTS'))) {
                throw $e;
            }
            self::markTestSkipped('Redis is not reachable: '.$e->getMessage());
        }
    }
}
