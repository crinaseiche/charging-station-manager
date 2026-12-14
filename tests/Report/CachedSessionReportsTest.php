<?php

declare(strict_types=1);

namespace App\Tests\Report;

use App\Api\SessionReportQuery;
use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Message\Event\SessionCompleted;
use App\MessageHandler\InvalidateReportCacheHandler;
use App\Report\CachedSessionReports;
use App\Report\SessionReportService;
use App\Tests\Support\CleansDatabase;
use App\Tests\Support\RequiresRedis;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Adapter\RedisTagAwareAdapter;

/** Cache-aside for the session report against a REAL Redis (Task 021); the app's test pool is in memory. */
#[Group('redis')]
final class CachedSessionReportsTest extends KernelTestCase
{
    use CleansDatabase;
    use RequiresRedis;

    private EntityManagerInterface $entityManager;
    private CachedSessionReports $reports;
    private ChargingStation $station;
    private RedisTagAwareAdapter $pool;

    protected function setUp(): void
    {
        self::redisOrSkip();
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->cleanDatabase($this->entityManager->getConnection());

        $this->pool = new RedisTagAwareAdapter(RedisAdapter::createConnection(self::redisUrl()), 'test-reports-'.bin2hex(random_bytes(4)));
        $this->reports = new CachedSessionReports(self::getContainer()->get(SessionReportService::class), $this->pool);

        $this->station = new ChargingStation('Cache Station', 'SN-CACHE', '1 Example Street', 22.0, StationStatus::Active);
        $this->entityManager->persist($this->station);
        $this->completeSession(10_000);
    }

    protected function tearDown(): void
    {
        if (isset($this->pool)) {
            $this->pool->clear(); // this test's namespace only, tag sets included
        }
        parent::tearDown();
    }

    private function completeSession(int $energyWh): void
    {
        $session = new ChargingSession($this->station, 0, 35, 'EUR', new \DateTimeImmutable('2026-11-10 09:00:00'));
        $session->complete($energyWh, 350, new \DateTimeImmutable('2026-11-10 10:00:00'));
        $this->entityManager->persist($session);
        $this->entityManager->flush();
    }

    private function november(?bool &$hit = null): int
    {
        return $this->reports->reportFor(new SessionReportQuery('2026-11-01', '2026-11-30'), $hit)->totals->energyWh;
    }

    public function testAMissComputesAndStoresAHitServesTheCopy(): void
    {
        self::assertSame(10_000, $this->november($hit));
        self::assertFalse($hit, 'first request: computed from MySQL');

        self::assertSame(10_000, $this->november($hit));
        self::assertTrue($hit, 'second request: served from Redis');
    }

    public function testTheCopyIsStaleUntilInvalidatedThenFresh(): void
    {
        $this->november();
        $this->completeSession(5_000);

        self::assertSame(10_000, $this->november($hit), 'cache-aside serves the stored copy: MySQL changed, Redis did not');
        self::assertTrue($hit);

        self::assertTrue($this->reports->invalidate());
        self::assertSame(15_000, $this->november($hit));
        self::assertFalse($hit);
    }

    public function testEachPeriodAndGroupingHasItsOwnKey(): void
    {
        $this->november();
        $this->reports->reportFor(new SessionReportQuery('2026-11-01', '2026-11-15'), $hit);

        self::assertFalse($hit);
    }

    public function testTheSessionCompletedEventInvalidatesTheCache(): void
    {
        $this->november();
        $this->completeSession(5_000);

        $handler = new InvalidateReportCacheHandler($this->reports, new NullLogger());
        $handler(new SessionCompleted('0193b1d2-0000-7000-8000-000000000001', 1, 1, 'SN-CACHE', 5_000, 350, 'EUR', '2026-11-10T10:00:00+00:00', '2026-11-10T10:00:00+00:00'));

        self::assertSame(15_000, $this->november($hit));
        self::assertFalse($hit);
    }

    public function testAnUnreachableRedisFallsBackToMySql(): void
    {
        // Nothing listens on port 1. The adapter connects lazily, logs the failure and the callback runs.
        $down = new RedisTagAwareAdapter(RedisAdapter::createConnection('redis://127.0.0.1:1', ['lazy' => true, 'timeout' => 1]));
        $reports = new CachedSessionReports(self::getContainer()->get(SessionReportService::class), $down);

        self::assertSame(10_000, $reports->reportFor(new SessionReportQuery('2026-11-01', '2026-11-30'), $hit)->totals->energyWh);
        self::assertFalse($hit);
        self::assertFalse($reports->invalidate(), 'invalidation reports the failure instead of throwing');
    }
}
