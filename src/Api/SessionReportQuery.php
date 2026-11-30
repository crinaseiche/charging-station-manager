<?php

declare(strict_types=1);

namespace App\Api;

use App\Enum\ReportGroupBy;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of GET /api/v1/reports/sessions. Dates are calendar days in UTC; both ends are included.
 */
final class SessionReportQuery
{
    public function __construct(
        #[Assert\Date]
        #[OA\Property(description: 'First day (YYYY-MM-DD, UTC). Default: 29 days before "to".', example: '2026-11-01')]
        public ?string $from = null,
        #[Assert\Date]
        #[OA\Property(description: 'Last day (YYYY-MM-DD, UTC), included. Default: today.', example: '2026-11-30')]
        public ?string $to = null,
        #[OA\Property(description: 'One row per station or per day.')]
        public ReportGroupBy $groupBy = ReportGroupBy::Station,
    ) {
    }
}
