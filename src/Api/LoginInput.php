<?php

declare(strict_types=1);

namespace App\Api;

use OpenApi\Attributes as OA;

/**
 * Request body of POST /api/v1/auth/token. (Documentation only: the json_login authenticator of the
 * firewall reads the JSON before any controller runs.).
 */
final class LoginInput
{
    #[OA\Property(example: 'operator@example.test')]
    public string $email;

    #[OA\Property(example: 'operator-dev-password')]
    public string $password;
}
