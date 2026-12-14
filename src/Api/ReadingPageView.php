<?php

declare(strict_types=1);

namespace App\Api;

use OpenApi\Attributes as OA;

/** One page of meter readings from DynamoDB (Task 020), newest first. */
final readonly class ReadingPageView
{
    /** @param list<array{readingId: string, meterWh: int, measuredAt: string}> $data */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(properties: [
            new OA\Property(property: 'readingId', type: 'string'),
            new OA\Property(property: 'meterWh', type: 'integer'),
            new OA\Property(property: 'measuredAt', type: 'string', example: '2026-12-14T09:00:00Z'),
        ], type: 'object'))]
        public array $data,
        #[OA\Property(description: 'Pass as ?cursor= for the next page; null on the last page.')]
        public ?string $nextCursor,
    ) {
    }
}
