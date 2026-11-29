<?php

declare(strict_types=1);

namespace App\Service;

/**
 * A request that is valid in itself but conflicts with the current state (HTTP 409 in the API).
 */
abstract class ConflictException extends \RuntimeException
{
}
