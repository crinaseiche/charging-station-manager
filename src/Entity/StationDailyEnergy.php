<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Analytics projection fed by SessionCompleted events (Task 018): per station, day (UTC, from the session end) and
 * currency, the number of sessions, the energy and the revenue. A read model, eventually consistent with the
 * sessions: updated by increments, so the order in which events arrive does not matter.
 */
#[ORM\Entity]
#[ORM\Table(name: 'station_daily_energy')]
#[ORM\UniqueConstraint(name: 'uniq_station_daily_energy', columns: ['station_id', 'day', 'currency'])]
class StationDailyEnergy
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::INTEGER)]
    private int $stationId;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $day;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(type: Types::INTEGER)]
    private int $sessions;

    // BIGINT: DBAL 4 hydrates it as int, or as a numeric string beyond PHP_INT_MAX.
    #[ORM\Column(type: Types::BIGINT)]
    private int|string $energyWh;

    #[ORM\Column(type: Types::BIGINT)]
    private int|string $revenueCents;

    public function __construct(int $stationId, \DateTimeImmutable $day, string $currency)
    {
        $this->stationId = $stationId;
        $this->day = $day;
        $this->currency = $currency;
        $this->sessions = 0;
        $this->energyWh = 0;
        $this->revenueCents = 0;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getStationId(): int
    {
        return $this->stationId;
    }

    public function getDay(): \DateTimeImmutable
    {
        return $this->day;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getSessions(): int
    {
        return $this->sessions;
    }

    public function getEnergyWh(): int
    {
        return (int) $this->energyWh;
    }

    public function getRevenueCents(): int
    {
        return (int) $this->revenueCents;
    }
}
