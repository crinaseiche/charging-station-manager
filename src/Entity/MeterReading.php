<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A stored meter reading (Task 018, increment B). Written with SQL by App\Telemetry\MeterReadingStore; the unique
 * reading_id makes a redelivered or resent reading harmless. "consumer" records which consumer stored it
 * (messenger or native), for the throughput experiments.
 */
#[ORM\Entity]
#[ORM\Table(name: 'meter_reading')]
#[ORM\UniqueConstraint(name: 'uniq_meter_reading_reading', columns: ['reading_id'])]
class MeterReading
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 36)]
    private string $readingId;

    #[ORM\Column]
    private int $stationId;

    #[ORM\Column(type: Types::BIGINT)]
    private int|string $meterWh;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $measuredAt;

    #[ORM\Column(length: 16)]
    private string $consumer;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $storedAt;

    public function __construct(string $readingId, int $stationId, int $meterWh, \DateTimeImmutable $measuredAt, string $consumer, \DateTimeImmutable $storedAt)
    {
        $this->readingId = $readingId;
        $this->stationId = $stationId;
        $this->meterWh = $meterWh;
        $this->measuredAt = $measuredAt;
        $this->consumer = $consumer;
        $this->storedAt = $storedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getReadingId(): string
    {
        return $this->readingId;
    }

    public function getStationId(): int
    {
        return $this->stationId;
    }

    public function getMeterWh(): int
    {
        return (int) $this->meterWh;
    }

    public function getMeasuredAt(): \DateTimeImmutable
    {
        return $this->measuredAt;
    }

    public function getConsumer(): string
    {
        return $this->consumer;
    }

    public function getStoredAt(): \DateTimeImmutable
    {
        return $this->storedAt;
    }
}
