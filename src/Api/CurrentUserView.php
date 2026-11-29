<?php

declare(strict_types=1);

namespace App\Api;

final readonly class CurrentUserView
{
    /** @param list<string> $roles */
    public function __construct(
        public string $email,
        public array $roles,
    ) {
    }
}
