<?php

declare(strict_types=1);

namespace App\Message\Telemetry;

/**
 * A meter reading sent by a charging station (Task 018, increment B: high-volume telemetry).
 *
 * Published STRAIGHT to RabbitMQ (exchange "telemetry"), without the outbox: no business row is written together with
 * it, so there is no dual write to protect. Losing the publish is detected by the producer (publisher confirms and
 * nacks), not by a transaction. readingId is the station's own id for the reading, so a resend is recognisable.
 *
 * sessionId (Task 022): the charging session the reading belongs to, set by the ingestion endpoint
 * (POST /api/v1/sessions/{id}/meter-values). Null for load-generator readings, which belong to no session.
 */
final readonly class MeterReadingReported
{
    public function __construct(
        public string $readingId,
        public int $stationId,
        public int $meterWh,
        /** ISO 8601, when the station measured it. */
        public string $measuredAt,
        public ?int $sessionId = null,
    ) {
    }
}
