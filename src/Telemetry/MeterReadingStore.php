<?php

declare(strict_types=1);

namespace App\Telemetry;

use App\Message\Telemetry\MeterReadingReported;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Stores meter readings idempotently (Task 018, increment B). Shared by both consumers (Messenger and native), so a
 * throughput comparison measures the consuming mechanism, not different storage code.
 *
 * One INSERT per reading, no explicit transaction (a single statement is atomic). The unique reading_id turns a
 * duplicate into "0 affected rows", the same trick as the event inbox, without a separate inbox table.
 *
 * TELEMETRY_SKIP_STORE=1 turns storing off (experiment only: measures the broker side without the MySQL commit).
 */
final class MeterReadingStore
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
        #[Autowire('%env(bool:TELEMETRY_SKIP_STORE)%')]
        private readonly bool $skipStore = false,
    ) {
    }

    /**
     * @return bool true if stored now, false if this reading was already stored
     *
     * @throws \InvalidArgumentException for a reading that can never be stored (retrying will not help)
     */
    public function store(MeterReadingReported $reading, string $consumer): bool
    {
        $measured = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $reading->measuredAt);
        if ($reading->stationId < 1 || $reading->meterWh < 0 || false === $measured) {
            throw new \InvalidArgumentException(sprintf('Invalid meter reading %s: station %d, meter %d Wh, measured at "%s".', $reading->readingId, $reading->stationId, $reading->meterWh, $reading->measuredAt));
        }
        if ($this->skipStore) {
            return true;
        }
        $measuredAt = $measured->setTimezone(new \DateTimeZone('UTC'));

        return 1 === $this->connection->executeStatement(
            'INSERT INTO meter_reading (reading_id, station_id, meter_wh, measured_at, consumer, stored_at)
             VALUES (:readingId, :stationId, :meterWh, :measuredAt, :consumer, :storedAt)
             ON DUPLICATE KEY UPDATE reading_id = reading_id',
            [
                'readingId' => $reading->readingId,
                'stationId' => $reading->stationId,
                'meterWh' => $reading->meterWh,
                'measuredAt' => $measuredAt->format('Y-m-d H:i:s'),
                'consumer' => $consumer,
                'storedAt' => $this->clock->now()->format('Y-m-d H:i:s'),
            ],
        );
    }
}
