<?php

declare(strict_types=1);

namespace App\Api;

/**
 * The running session of a station, as shown on station responses and in the station list.
 */
final readonly class ActiveSessionSummary
{
    public function __construct(
        public int $id,
        public \DateTimeImmutable $startedAt,
    ) {
    }
}
