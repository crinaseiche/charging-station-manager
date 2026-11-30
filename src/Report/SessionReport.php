<?php

declare(strict_types=1);

namespace App\Report;

use App\Enum\ReportGroupBy;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/**
 * Charging activity of a period: completed sessions, delivered energy and money, in integer cents of one currency.
 */
final readonly class SessionReport
{
    /**
     * @param list<SessionReportRow> $rows
     */
    public function __construct(
        #[OA\Property(example: '2026-11-01')]
        public string $from,
        #[OA\Property(example: '2026-11-30')]
        public string $to,
        public ReportGroupBy $groupBy,
        #[OA\Property(example: 'EUR')]
        public string $currency,
        public SessionReportRow $totals,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: SessionReportRow::class)))]
        public array $rows,
        #[OA\Property(description: 'true when there are more groups than the row cap; the totals still cover all of them.')]
        public bool $truncated = false,
    ) {
    }
}
