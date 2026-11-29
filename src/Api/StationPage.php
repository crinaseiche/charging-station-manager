<?php

declare(strict_types=1);

namespace App\Api;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/**
 * Response of the station list: one page of stations plus pagination metadata.
 */
final readonly class StationPage
{
    /**
     * @param list<StationView> $data
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: StationView::class)))]
        public array $data,
        public PageMeta $meta,
    ) {
    }
}
