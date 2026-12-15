<?php

declare(strict_types=1);

namespace App\Monitoring;

/**
 * All active sessions (from MySQL) with their latest reading (from DynamoDB). When the telemetry store is
 * unavailable, the sessions are still listed, without readings, and telemetryAvailable is false.
 */
final readonly class LiveOverview
{
    /** @param list<LiveSessionRow> $rows */
    public function __construct(
        public array $rows,
        public bool $telemetryAvailable,
    ) {
    }
}
