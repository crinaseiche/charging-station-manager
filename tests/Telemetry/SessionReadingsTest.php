<?php

declare(strict_types=1);

namespace App\Tests\Telemetry;

use App\Message\Telemetry\MeterReadingReported;
use App\Messaging\EventId;
use App\Telemetry\DynamoDb\DynamoMeterReadingStore;
use App\Telemetry\DynamoDb\TelemetryReadings;
use App\Tests\Support\ResetsDynamoDb;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/** Session-aware readings (Task 022): the readings of one charging session and the latest reading per station. */
#[Group('dynamodb')]
final class SessionReadingsTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use ResetsDynamoDb;

    private DynamoMeterReadingStore $store;
    private TelemetryReadings $readings;

    protected function setUp(): void
    {
        self::mockTime('2026-12-15 12:00:00 UTC'); // reads hide readings whose TTL (30 days) has passed
        self::bootKernel();
        $this->resetTelemetryTable();
        $this->store = self::getContainer()->get(DynamoMeterReadingStore::class);
        $this->readings = self::getContainer()->get(TelemetryReadings::class);
    }

    private function store(int $station, ?int $session, string $at, int $wh): void
    {
        $this->store->store(new MeterReadingReported(EventId::generate(), $station, $wh, $at, $session), 'messenger');
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} */
    private function window(): array
    {
        return [new \DateTimeImmutable('2026-12-15T10:00:00Z'), new \DateTimeImmutable('2026-12-15T11:00:00Z')];
    }

    public function testForSessionReturnsOnlyThatSessionsReadingsOldestFirst(): void
    {
        $this->store(7, 41, '2026-12-15T09:59:00+00:00', 500);   // previous session, before the window
        $this->store(7, 42, '2026-12-15T10:00:05+00:00', 1_000);
        $this->store(7, 42, '2026-12-15T10:00:10+00:00', 1_015);
        $this->store(7, 99, '2026-12-15T10:00:12+00:00', 7_777); // another session id inside the window
        $this->store(7, 42, '2026-12-15T10:00:15+00:00', 1_030);
        $this->store(8, 42, '2026-12-15T10:00:15+00:00', 9_999); // another station

        [$from, $to] = $this->window();
        $readings = $this->readings->forSession(7, 42, $from, $to);

        self::assertSame([1_000, 1_015, 1_030], array_column($readings, 'meterWh'));
        self::assertSame('2026-12-15T10:00:05Z', $readings[0]['measuredAt']);
    }

    public function testForSessionKeepsTheNewestReadingsWhenCapped(): void
    {
        for ($i = 0; $i < 12; ++$i) {
            $this->store(7, 42, sprintf('2026-12-15T10:00:%02d+00:00', $i * 5), 1_000 + $i);
        }
        $this->store(7, 99, '2026-12-15T10:00:58+00:00', 5); // filtered out, must not use up the cap

        [$from, $to] = $this->window();

        self::assertSame([1_007, 1_008, 1_009, 1_010, 1_011], array_column($this->readings->forSession(7, 42, $from, $to, 5), 'meterWh'));
    }

    public function testForSessionIsEmptyWithoutReadings(): void
    {
        [$from, $to] = $this->window();

        self::assertSame([], $this->readings->forSession(7, 42, $from, $to));
    }

    public function testLatestForStationsReturnsTheSessionOfEachLatestReading(): void
    {
        $this->store(7, 42, '2026-12-15T10:00:05+00:00', 1_000);
        $this->store(7, 42, '2026-12-15T10:00:10+00:00', 1_015);
        $this->store(8, null, '2026-12-15T10:00:10+00:00', 300); // a reading without a session (load generator)

        $latest = $this->readings->latestForStations([7, 8, 9]);

        self::assertSame([7, 8], array_keys($latest), 'Station 9 has no reading.');
        self::assertSame(['meterWh' => 1_015, 'measuredAt' => '2026-12-15T10:00:10Z', 'sessionId' => 42], array_diff_key($latest[7], ['readingId' => true]));
        self::assertNull($latest[8]['sessionId']);
    }

    public function testLatestForStationsHandlesMoreThanOneBatch(): void
    {
        $this->store(150, 3, '2026-12-15T10:00:05+00:00', 10);

        $latest = $this->readings->latestForStations(range(1, 150));

        self::assertSame([150], array_keys($latest));
        self::assertSame([], $this->readings->latestForStations([]));
    }
}
