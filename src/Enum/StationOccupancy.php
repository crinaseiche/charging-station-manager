<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Whether someone is charging at a station right now. Derived, never stored (see docs/features/012-station-occupancy.md).
 *
 * It is separate from StationStatus on purpose: the status says whether the station is in service (set by people),
 * the occupancy says what is happening at it (follows from the sessions).
 */
enum StationOccupancy: string
{
    case Available = 'available';
    case Charging = 'charging';
    case Unavailable = 'unavailable';

    /**
     * An active session always wins: a car is connected even if the station was put into maintenance meanwhile,
     * and the operator has to see (and stop) that session.
     */
    public static function resolve(StationStatus $status, bool $hasActiveSession): self
    {
        if ($hasActiveSession) {
            return self::Charging;
        }

        return StationStatus::Active === $status ? self::Available : self::Unavailable;
    }
}
