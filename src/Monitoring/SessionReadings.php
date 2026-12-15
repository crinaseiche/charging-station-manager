<?php

declare(strict_types=1);

namespace App\Monitoring;

use AsyncAws\Core\Exception\Exception as AwsException;

/**
 * The telemetry reads the monitoring needs (Task 022). Implemented by App\Telemetry\DynamoDb\TelemetryReadings;
 * an interface so the monitoring rules can be tested without DynamoDB.
 */
interface SessionReadings
{
    /**
     * The newest $limit readings of one session, oldest first.
     *
     * @return list<array{readingId: string, meterWh: int, measuredAt: string}>
     *
     * @throws AwsException
     */
    public function forSession(int $stationId, int $sessionId, \DateTimeImmutable $from, \DateTimeImmutable $to, int $limit = 500): array;

    /**
     * The latest reading of each station that has one, with the session it belongs to (null: no session).
     *
     * @param list<int> $stationIds
     *
     * @return array<int, array{readingId: string, meterWh: int, measuredAt: string, sessionId: ?int}>
     *
     * @throws AwsException
     */
    public function latestForStations(array $stationIds): array;
}
