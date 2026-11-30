<?php

declare(strict_types=1);

namespace App\Report;

use OpenApi\Attributes as OA;

final readonly class SessionReportRow
{
    public function __construct(
        #[OA\Property(description: 'Station id or day (YYYY-MM-DD); "total" in the totals row.')]
        public string $key,
        #[OA\Property(description: 'Station name or day; "Total" in the totals row.')]
        public string $label,
        #[OA\Property(description: 'Completed sessions that ended in the period.')]
        public int $sessions,
        #[OA\Property(description: 'Energy delivered, in Wh.')]
        public int $energyWh,
        #[OA\Property(description: 'What the sessions cost (sum of session costs), in cents.')]
        public int $billedCents,
        #[OA\Property(description: 'What has actually been paid (succeeded payments), in cents.')]
        public int $paidCents,
    ) {
    }
}
