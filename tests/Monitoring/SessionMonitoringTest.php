<?php

declare(strict_types=1);

namespace App\Tests\Monitoring;

use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Monitoring\SessionMonitoring;
use App\Monitoring\SessionReadings;
use App\Monitoring\TelemetryUnavailableException;
use App\Repository\ChargingSessionRepository;
use App\Tests\Support\CleansDatabase;
use AsyncAws\Core\Exception\Http\NetworkException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The monitoring read model (Task 022): MySQL session + DynamoDB readings, here a fake reader. Readings are monitoring
 * data only, so every derived value is informational and nothing here touches billing.
 */
final class SessionMonitoringTest extends KernelTestCase
{
    use CleansDatabase;

    private EntityManagerInterface $entityManager;
    private FakeSessionReadings $readings;
    private SessionMonitoring $monitoring;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->cleanDatabase($this->entityManager->getConnection());
        $this->readings = new FakeSessionReadings();
        $this->monitoring = new SessionMonitoring($this->readings, self::getContainer()->get(ChargingSessionRepository::class), new MockClock('2026-12-15 10:10:00 UTC'));
    }

    private function session(string $name = 'Monitor Station', string $startedAt = '2026-12-15 10:00:00 UTC'): ChargingSession
    {
        $station = new ChargingStation($name, 'SN-'.random_int(1, 999_999_999), '1 Example Street, Sampletown', 22.0, StationStatus::Active);
        $session = new ChargingSession($station, 10_000, 35, 'EUR', new \DateTimeImmutable($startedAt));
        $this->entityManager->persist($station);
        $this->entityManager->persist($session);
        $this->entityManager->flush();

        return $session;
    }

    /** @return array{readingId: string, meterWh: int, measuredAt: string} */
    private static function reading(int $wh, string $at): array
    {
        return ['readingId' => 'r-'.$wh, 'meterWh' => $wh, 'measuredAt' => $at];
    }

    public function testAnActiveSessionShowsEnergySoFarPowerAndAge(): void
    {
        $session = $this->session();
        $this->readings->sessions[(int) $session->getId()] = [
            self::reading(10_000, '2026-12-15T10:00:30Z'),
            self::reading(10_500, '2026-12-15T10:05:00Z'),
            self::reading(11_000, '2026-12-15T10:09:00Z'), // 500 Wh in 240 s = 7.5 kW
        ];

        $monitor = $this->monitoring->forSession($session);

        self::assertSame('active', $monitor->status);
        self::assertSame(11_000, $monitor->latestMeterWh);
        self::assertSame(1_000, $monitor->energySoFarWh);
        self::assertSame(7.5, $monitor->powerKw);
        self::assertSame(60, $monitor->secondsSinceLastReading);
        self::assertFalse($monitor->stale);
        self::assertSame([['t' => '2026-12-15T10:00:30Z', 'kWh' => 0.0], ['t' => '2026-12-15T10:05:00Z', 'kWh' => 0.5], ['t' => '2026-12-15T10:09:00Z', 'kWh' => 1.0]], $monitor->series);
        self::assertSame(['r-11000', 'r-10500', 'r-10000'], array_column($monitor->readings, 'readingId'), 'History is newest first.');
        self::assertNull($monitor->comparison);
    }

    public function testWithoutReadingsNothingIsDerived(): void
    {
        $monitor = $this->monitoring->forSession($this->session(startedAt: '2026-12-15 10:09:00 UTC'));

        self::assertNull($monitor->latestMeterWh);
        self::assertNull($monitor->energySoFarWh);
        self::assertNull($monitor->powerKw);
        self::assertNull($monitor->secondsSinceLastReading);
        self::assertFalse($monitor->stale, 'Started 60 s ago: no reading yet is normal.');
        self::assertSame([], $monitor->series);
    }

    public function testAnActiveSessionWithoutRecentReadingsIsStale(): void
    {
        $silent = $this->monitoring->forSession($this->session());
        self::assertTrue($silent->stale, 'Started 10 minutes ago and never reported.');

        $session = $this->session('Second Station');
        $this->readings->sessions[(int) $session->getId()] = [self::reading(10_100, '2026-12-15T10:07:59Z')];
        $quiet = $this->monitoring->forSession($session);
        self::assertTrue($quiet->stale, 'Last reading 121 s ago.');
        self::assertNull($quiet->powerKw, 'One reading gives no power.');
    }

    public function testACompletedSessionComparesTheStopReadingWithTheLastReading(): void
    {
        $session = $this->session();
        $session->complete(11_040, 39, new \DateTimeImmutable('2026-12-15 10:09:30 UTC'));
        $this->entityManager->flush();
        $this->readings->sessions[(int) $session->getId()] = [self::reading(10_500, '2026-12-15T10:05:00Z'), self::reading(11_000, '2026-12-15T10:09:00Z')];

        $monitor = $this->monitoring->forSession($session);

        self::assertSame('completed', $monitor->status);
        self::assertSame(['meterStopWh' => 11_040, 'lastReadingWh' => 11_000, 'differenceWh' => 40], $monitor->comparison);
        self::assertFalse($monitor->stale, 'A completed session is never stale.');
        self::assertNull($monitor->powerKw, 'No current power after the stop.');
    }

    public function testTheOverviewIgnoresALatestReadingOfAPreviousSession(): void
    {
        $current = $this->session('Current Station');
        $reused = $this->session('Reused Station');
        $this->readings->latest[(int) $current->getStation()->getId()] = self::reading(12_000, '2026-12-15T10:09:50Z') + ['sessionId' => $current->getId()];
        $this->readings->latest[(int) $reused->getStation()->getId()] = self::reading(90_000, '2026-12-15T09:00:00Z') + ['sessionId' => 1];

        $rows = $this->monitoring->activeOverview()->rows;

        $byName = array_column(array_map(static fn ($row): array => (array) $row, $rows), null, 'stationName');
        self::assertSame(2_000, $byName['Current Station']['energySoFarWh']);
        self::assertNull($byName['Reused Station']['latestMeterWh'], 'The LATEST item belongs to an older session.');
        self::assertTrue($byName['Reused Station']['stale']);
    }

    public function testAnUnreachableStoreIsReported(): void
    {
        $session = $this->session();
        $this->readings->failure = new NetworkException('Connection refused');

        try {
            $this->monitoring->forSession($session);
            self::fail('Expected TelemetryUnavailableException.');
        } catch (TelemetryUnavailableException) {
        }

        $overview = $this->monitoring->activeOverview();
        self::assertFalse($overview->telemetryAvailable);
        self::assertCount(1, $overview->rows, 'The sessions still come from MySQL.');
        self::assertNull($overview->rows[0]->latestMeterWh);
    }
}

/** In-memory SessionReadings: readings per session id, LATEST items per station id. */
final class FakeSessionReadings implements SessionReadings
{
    /** @var array<int, list<array{readingId: string, meterWh: int, measuredAt: string}>> */
    public array $sessions = [];
    /** @var array<int, array{readingId: string, meterWh: int, measuredAt: string, sessionId: ?int}> */
    public array $latest = [];
    public ?\Throwable $failure = null;

    public function forSession(int $stationId, int $sessionId, \DateTimeImmutable $from, \DateTimeImmutable $to, int $limit = 500): array
    {
        if (null !== $this->failure) {
            throw $this->failure;
        }

        return \array_slice($this->sessions[$sessionId] ?? [], -$limit);
    }

    public function latestForStations(array $stationIds): array
    {
        if (null !== $this->failure) {
            throw $this->failure;
        }

        return array_intersect_key($this->latest, array_flip($stationIds));
    }
}
