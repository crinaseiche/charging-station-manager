<?php

declare(strict_types=1);

namespace App\Monitoring;

/** One active session in the live overview (Task 022). Reading values are null when there is none for this session. */
final readonly class LiveSessionRow
{
    public function __construct(
        public int $sessionId,
        public int $stationId,
        public string $stationName,
        public string $startedAt,
        public int $meterStartWh,
        public ?int $latestMeterWh,
        public ?string $latestAt,
        public ?int $energySoFarWh,
        public ?int $secondsSinceLastReading,
        public bool $stale,
    ) {
    }
}
