<?php

declare(strict_types=1);

namespace App\Api;

final readonly class PageMeta
{
    public function __construct(
        public int $page,
        public int $limit,
        public int $total,
        public int $pages,
    ) {
    }
}
