<?php

declare(strict_types=1);

namespace App\Api;

use OpenApi\Attributes as OA;

final readonly class TokenView
{
    public function __construct(
        #[OA\Property(example: 'Bearer')]
        public string $tokenType,
        #[OA\Property(description: 'Send it as "Authorization: Bearer <token>". Shown only once.')]
        public string $token,
        public \DateTimeImmutable $expiresAt,
    ) {
    }
}
