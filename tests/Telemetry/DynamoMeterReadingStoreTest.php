<?php

declare(strict_types=1);

namespace App\Tests\Telemetry;

use App\Message\Telemetry\MeterReadingReported;
use App\Messaging\EventId;
use App\Telemetry\DynamoDb\DynamoMeterReadingStore;
use App\Telemetry\DynamoDb\TelemetryReadings;
use App\Telemetry\DynamoDb\TelemetryTable;
use App\Tests\Support\ResetsDynamoDb;
use AsyncAws\DynamoDb\DynamoDbClient;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/** The DynamoDB telemetry store and read side (Task 020) against DynamoDB Local. */
#[Group('dynamodb')]
final class DynamoMeterReadingStoreTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use ResetsDynamoDb;

    private TelemetryTable $table;
    private DynamoMeterReadingStore $store;
    private TelemetryReadings $readings;

    protected function setUp(): void
    {
        self::mockTime('2026-12-14 12:00:00 UTC'); // reads hide readings whose TTL (30 days) has passed
        self::bootKernel();
        $this->table = $this->resetTelemetryTable();
        $this->store = self::getContainer()->get(DynamoMeterReadingStore::class);
        $this->readings = self::getContainer()->get(TelemetryReadings::class);
    }

    private function reading(string $at = '2026-12-14T10:00:00+01:00', int $wh = 1_000, int $station = 7, ?string $id = null): MeterReadingReported
    {
        return new MeterReadingReported($id ?? EventId::generate(), $station, $wh, $at);
    }

    public function testAReadingIsStoredOnceUnderItsCompositeKey(): void
    {
        $reading = $this->reading();

        self::assertTrue($this->store->store($reading, 'native'));
        self::assertFalse($this->store->store($reading, 'native'), 'The redelivery fails the attribute_not_exists condition.');

        $item = self::getContainer()->get(DynamoDbClient::class)->getItem([
            'TableName' => $this->table->name(),
            'Key' => ['PK' => ['S' => 'STATION#7'], 'SK' => ['S' => 'READING#2026-12-14T09:00:00Z#'.$reading->readingId]],
            'ConsistentRead' => true,
        ])->getItem();
        self::assertSame('1000', $item['meterWh']->getN());
        self::assertStringStartsWith('DAY#2026-12-14#', (string) $item['GSI1PK']->getS());
        self::assertSame((string) (new \DateTimeImmutable('2026-12-14T09:00:00Z'))->modify('+30 days')->getTimestamp(), $item['expiresAt']->getN());
        self::assertSame(1, $this->readings->latest(7, true)['updates'] ?? null, 'The duplicate did not move "latest" again.');
    }

    public function testLatestOnlyMovesForwardInTime(): void
    {
        $this->store->store($this->reading('2026-12-14T10:00:00+00:00', 2_000), 'native');
        $this->store->store($this->reading('2026-12-14T09:00:00+00:00', 1_000), 'native'); // late, out of order
        $this->store->store($this->reading('2026-12-14T11:00:00+00:00', 3_000), 'native');

        $latest = $this->readings->latest(7, true);
        self::assertNotNull($latest);
        self::assertSame(3_000, $latest['meterWh']);
        self::assertSame('2026-12-14T11:00:00Z', $latest['measuredAt']);
        self::assertSame(2, $latest['updates'], 'The out-of-order reading was stored but did not update "latest".');
        self::assertNull($this->readings->latest(8, false));
    }

    public function testPagesAreNewestFirstAndTheCursorContinues(): void
    {
        for ($minute = 0; $minute < 5; ++$minute) {
            $this->store->store($this->reading(sprintf('2026-12-14T09:%02d:00+00:00', $minute), $minute), 'native');
        }
        $this->store->store($this->reading('2026-12-14T09:02:00+00:00', 99, 8), 'native'); // another station
        $from = new \DateTimeImmutable('2026-12-14T09:01:00Z');
        $to = new \DateTimeImmutable('2026-12-14T09:04:00Z');

        $first = $this->readings->page(7, $from, $to, 2);
        self::assertSame([4, 3], array_column($first->items, 'meterWh'));
        self::assertNotNull($first->nextCursor);
        $second = $this->readings->page(7, $from, $to, 2, $first->nextCursor);
        self::assertSame([2, 1], array_column($second->items, 'meterWh'), 'Range bounds are inclusive; station 8 is not mixed in.');
        $third = $this->readings->page(7, $from, $to, 2, $second->nextCursor);
        self::assertSame([], $third->items);
        self::assertNull($third->nextCursor);
    }

    public function testTheDayExportCountsEveryReadingAcrossShards(): void
    {
        for ($i = 0; $i < 40; ++$i) {
            $this->store->store($this->reading('2026-12-14T09:00:00+00:00', $i, 1 + $i % 5), 'native');
        }
        $this->store->store($this->reading('2026-12-15T09:00:00+00:00'), 'native');

        $perShard = $this->readings->dayExport(new \DateTimeImmutable('2026-12-14'));

        self::assertCount(TelemetryTable::SHARDS, $perShard);
        self::assertSame(40, array_sum($perShard));
    }

    public function testAnInvalidReadingIsRefusedBeforeAnyWrite(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->store->store($this->reading('not a time'), 'native');
    }

    public function testAnUnreachableStoreFailsWithARetryableError(): void
    {
        $unreachable = new DynamoDbClient(['endpoint' => 'http://127.0.0.1:9', 'region' => 'eu-central-1', 'accessKeyId' => 'local', 'accessKeySecret' => 'local']);
        $store = new DynamoMeterReadingStore($unreachable, $this->table, new \Symfony\Component\Clock\MockClock());

        try {
            $store->store($this->reading(), 'native');
            self::fail('A network failure must be thrown.');
        } catch (\Throwable $e) {
            self::assertInstanceOf(\AsyncAws\Core\Exception\Exception::class, $e);
            self::assertNotInstanceOf(\InvalidArgumentException::class, $e, 'Must not be mistaken for an invalid reading (those are not retried).');
        }
    }

    public function testTheSameReadingIdAtAnotherTimeIsASecondReading(): void
    {
        // Pinned difference to MySQL (unique reading_id): here the key includes the time, so a re-sent id with a
        // corrected timestamp is a new item. A redelivery of the SAME message stays a duplicate.
        $id = EventId::generate();

        self::assertTrue($this->store->store($this->reading('2026-12-14T10:00:00+00:00', id: $id), 'native'));
        self::assertTrue($this->store->store($this->reading('2026-12-14T10:05:00+00:00', id: $id), 'native'));
        self::assertFalse($this->store->store($this->reading('2026-12-14T10:05:00+00:00', id: $id), 'native'));
        self::assertCount(2, $this->readings->page(7, new \DateTimeImmutable('2026-12-14T00:00:00Z'), new \DateTimeImmutable('2026-12-14T23:59:59Z'), 10)->items);
    }

    public function testSetupIsIdempotent(): void
    {
        self::assertFalse($this->table->create(), 'The table already exists: nothing changes.');
    }
}
