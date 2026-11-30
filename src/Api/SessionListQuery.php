<?php

declare(strict_types=1);

namespace App\Api;

use App\Enum\SessionStatus;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of GET /api/v1/sessions. Sessions are always listed newest first.
 */
final class SessionListQuery
{
    public function __construct(
        #[Assert\Range(min: 1, max: 1_000_000)]
        #[OA\Property(example: 1)]
        public int $page = 1,
        #[Assert\Range(min: 1, max: 100)]
        #[OA\Property(example: 20)]
        public int $limit = 20,
        #[Assert\Positive]
        #[OA\Property(description: 'Only sessions of this station.')]
        public ?int $stationId = null,
        #[OA\Property(description: 'Only sessions with this status.')]
        public ?SessionStatus $status = null,
        #[OA\Property(description: 'true: only sessions flagged for operator review (active for unusually long); false: only the others.')]
        public ?bool $stale = null,
    ) {
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->limit;
    }
}
