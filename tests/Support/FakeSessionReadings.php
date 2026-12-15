<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Monitoring\SessionReadings;

/** In-memory SessionReadings: readings per session id, LATEST items per station id. */
final class FakeSessionReadings implements SessionReadings
{
    /** @var array<int, list<array{readingId: string, meterWh: int, measuredAt: string}>> */
    public array $sessions = [];
    /** @var array<int, array{readingId: string, meterWh: int, measuredAt: string, sessionId: ?int}> */
    public array $latest = [];
    public ?\Throwable $failure = null;

    public function forSession(int $stationId, int $sessionId, \DateTimeImmutable $from, \DateTimeImmutable $to, int $limit = 500): array
    {
        if (null !== $this->failure) {
            throw $this->failure;
        }

        return \array_slice($this->sessions[$sessionId] ?? [], -$limit);
    }

    public function latestForStations(array $stationIds): array
    {
        if (null !== $this->failure) {
            throw $this->failure;
        }

        return array_intersect_key($this->latest, array_flip($stationIds));
    }
}
