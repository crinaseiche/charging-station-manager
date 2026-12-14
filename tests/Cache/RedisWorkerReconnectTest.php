<?php

declare(strict_types=1);

namespace App\Tests\Cache;

use App\Tests\Support\RequiresRedis;
use PHPUnit\Framework\Attributes\Group;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\VarExporter\LazyObjectInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Long-running workers must not keep a dead Redis connection. Found on the dev stack (integration check after Task 021):
 * while the `redis` container was stopped, a reconnect attempt failed (DNS), and from then on phpredis answered
 * "Redis server went away" on that connection even after Redis was back, so the analytics consumer could not invalidate
 * the report cache until it was restarted. The shared connection service is tagged `kernel.reset`, so Messenger's
 * ResetServicesListener drops it after every message and the next message connects again.
 *
 * The failed-reconnect state itself cannot be produced safely against a shared Redis (it needs the server to be
 * unreachable); this test pins the mechanism: a reset drops the connection, the next use reconnects.
 */
#[Group('redis')]
final class RedisWorkerReconnectTest extends KernelTestCase
{
    use RequiresRedis;

    public function testServicesResetBetweenMessagesDropsTheRedisConnectionAndTheNextUseReconnects(): void
    {
        self::redisOrSkip();
        self::bootKernel();
        $container = self::getContainer();

        $connection = $container->get('app.redis_connection');
        self::assertInstanceOf(\Redis::class, $connection);
        self::assertInstanceOf(LazyObjectInterface::class, $connection, 'a lazy proxy that can drop its connection');
        /** @var CacheItemPoolInterface $pool the rate limiter pool uses the shared connection */
        $pool = $container->get('cache.rate_limiter');
        $key = 'reconnect-test-'.bin2hex(random_bytes(4));

        self::assertTrue($pool->save($pool->getItem($key)->set(1)->expiresAfter(60)));
        self::assertTrue($connection->isLazyObjectInitialized(), 'the pool opened the shared connection');

        $resetter = $container->get('services_resetter');
        self::assertInstanceOf(ResetInterface::class, $resetter);
        $resetter->reset(); // what Messenger's ResetServicesListener does after each handled message

        self::assertFalse($connection->isLazyObjectInitialized(), 'the reset dropped the connection');
        self::assertTrue($pool->save($pool->getItem($key)->set(2)->expiresAfter(60)), 'the next use reconnects');
        self::assertSame(2, $pool->getItem($key)->get());
        $pool->deleteItem($key);
    }
}
