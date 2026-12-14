<?php

declare(strict_types=1);

namespace App\Tests\RateLimit;

use App\Tests\Support\RequiresRedis;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\RedisStore;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * Why the limiter state must be shared (Task 021): two "app instances" (two factories, two connections) limit the
 * same key to 10. With per-instance memory each allows 10 (20 in total); with Redis they allow 10 together.
 */
#[Group('redis')]
final class SharedRateLimiterTest extends TestCase
{
    use RequiresRedis;

    private const array CONFIG = ['id' => 'shared-test', 'policy' => 'fixed_window', 'limit' => 10, 'interval' => '1 minute'];

    private function instanceOnRedis(string $namespace): RateLimiterFactory
    {
        $connection = RedisAdapter::createConnection(self::redisUrl());

        return new RateLimiterFactory(self::CONFIG, new CacheStorage(new RedisAdapter($connection, $namespace)), new LockFactory(new RedisStore($connection)));
    }

    /** @param list<RateLimiterFactory> $instances */
    private function accepted(array $instances, string $key, int $perInstance): int
    {
        $accepted = 0;
        for ($i = 0; $i < $perInstance; ++$i) {
            foreach ($instances as $instance) {
                $accepted += $instance->create($key)->consume()->isAccepted() ? 1 : 0;
            }
        }

        return $accepted;
    }

    public function testPerInstanceMemoryLetsEachInstanceAllowTheFullLimit(): void
    {
        $instances = [new RateLimiterFactory(self::CONFIG, new InMemoryStorage()), new RateLimiterFactory(self::CONFIG, new InMemoryStorage())];

        self::assertSame(20, $this->accepted($instances, 'user-1', 12));
    }

    public function testRedisStateIsSharedSoTheLimitHoldsAcrossInstances(): void
    {
        self::redisOrSkip();
        $namespace = 'test-limiter-'.bin2hex(random_bytes(4));

        self::assertSame(10, $this->accepted([$this->instanceOnRedis($namespace), $this->instanceOnRedis($namespace)], 'user-1', 12));
    }
}
