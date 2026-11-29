<?php

declare(strict_types=1);

namespace App\Api;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/**
 * Response of the session list: one page of sessions plus pagination metadata.
 */
final readonly class SessionPage
{
    /**
     * @param list<SessionView> $data
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: SessionView::class)))]
        public array $data,
        public PageMeta $meta,
    ) {
    }
}
