<?php

declare(strict_types=1);

namespace App\Api;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of GET /api/v1/stations/{id}/readings (Task 020). Without from/to: the last 24 hours.
 * Paging is by cursor (DynamoDB has no OFFSET): pass the previous page's nextCursor unchanged.
 */
final class ReadingListQuery
{
    private const string FORMAT = 'Y-m-d\TH:i:sP';

    public function __construct(
        #[Assert\DateTime(format: self::FORMAT, message: 'Use ISO 8601, for example 2026-12-14T09:00:00Z.')]
        #[OA\Property(description: 'Start of the range (inclusive), ISO 8601.', example: '2026-12-14T00:00:00Z')]
        public ?string $from = null,
        #[Assert\DateTime(format: self::FORMAT, message: 'Use ISO 8601, for example 2026-12-14T09:00:00Z.')]
        #[OA\Property(description: 'End of the range (inclusive), ISO 8601. Default: now.', example: '2026-12-14T23:59:59Z')]
        public ?string $to = null,
        #[Assert\Range(min: 1, max: 100)]
        #[OA\Property(example: 50)]
        public int $limit = 50,
        #[Assert\Length(max: 512)]
        #[OA\Property(description: 'nextCursor of the previous page.')]
        public ?string $cursor = null,
    ) {
    }

    public function toTime(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return self::parse($this->to) ?? $now;
    }

    public function fromTime(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return self::parse($this->from) ?? $this->toTime($now)->modify('-24 hours');
    }

    #[Assert\IsTrue(message: '"from" must not be after "to".')]
    public function isRangeValid(): bool
    {
        $from = self::parse($this->from);
        $to = self::parse($this->to);

        return null === $from || null === $to || $from <= $to; // a bad format is reported by its own constraint
    }

    private static function parse(?string $value): ?\DateTimeImmutable
    {
        return null === $value ? null : (\DateTimeImmutable::createFromFormat(self::FORMAT, $value) ?: null);
    }
}
