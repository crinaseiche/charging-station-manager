<?php

declare(strict_types=1);

namespace App\Api;

use OpenApi\Attributes as OA;

/**
 * Money of a session: integer cents and a currency. Added in API v1 next to the flat (now deprecated)
 * fields costCents and currency of the session response; both carry the same values.
 */
final readonly class CostView
{
    public function __construct(
        #[OA\Property(description: 'Total cost in cents.', example: 893)]
        public int $amountCents,
        #[OA\Property(example: 'EUR')]
        public string $currency,
    ) {
    }
}
