<?php

declare(strict_types=1);

namespace App\Telemetry\DynamoDb;

/** One page of a station's readings (AP1). nextCursor is null on the last page. */
final readonly class ReadingPage
{
    /** @param list<array{readingId: string, meterWh: int, measuredAt: string}> $items */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {
    }
}
