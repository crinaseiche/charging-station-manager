<?php

declare(strict_types=1);

namespace App\Messaging;

use App\Message\Event\SessionCompleted;
use Doctrine\DBAL\Connection;

/**
 * Adds one completed session to station_daily_energy with a single upsert. Increments commute, so events may arrive
 * in any order (retries and parallel consumers reorder them) and the totals are still right.
 */
final class StationDailyEnergyProjection
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function add(SessionCompleted $event): void
    {
        $day = new \DateTimeImmutable($event->endedAt)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');

        $this->connection->executeStatement(
            'INSERT INTO station_daily_energy (station_id, day, currency, sessions, energy_wh, revenue_cents)
             VALUES (:station, :day, :currency, 1, :energy, :revenue) AS new
             ON DUPLICATE KEY UPDATE
                 sessions = station_daily_energy.sessions + 1,
                 energy_wh = station_daily_energy.energy_wh + new.energy_wh,
                 revenue_cents = station_daily_energy.revenue_cents + new.revenue_cents',
            [
                'station' => $event->stationId,
                'day' => $day,
                'currency' => $event->currency,
                'energy' => $event->energyWh,
                'revenue' => $event->costCents,
            ],
        );
    }
}
