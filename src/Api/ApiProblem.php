<?php

declare(strict_types=1);

namespace App\Api;

use OpenApi\Attributes as OA;

/**
 * Error response of the API, shaped like an RFC 9457 "problem details" document
 * (content type application/problem+json).
 */
final readonly class ApiProblem
{
    /**
     * @param list<array{field: string, message: string}>|null $violations
     */
    public function __construct(
        #[OA\Property(example: 'about:blank')]
        public string $type,
        #[OA\Property(example: 'Unprocessable Content')]
        public string $title,
        #[OA\Property(example: 422)]
        public int $status,
        public string $detail,
        #[OA\Property(
            description: 'Validation errors, one entry per invalid field. Only present for 422.',
            type: 'array',
            items: new OA\Items(
                properties: [
                    new OA\Property(property: 'field', type: 'string', example: 'maxPowerKw'),
                    new OA\Property(property: 'message', type: 'string', example: 'This value should be positive.'),
                ],
                type: 'object',
            ),
        )]
        public ?array $violations = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $body = ['type' => $this->type, 'title' => $this->title, 'status' => $this->status, 'detail' => $this->detail];
        if (null !== $this->violations) {
            $body['violations'] = $this->violations;
        }

        return $body;
    }
}
