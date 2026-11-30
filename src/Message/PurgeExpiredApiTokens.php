<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Produced by the scheduler every hour: "delete expired API tokens".
 */
final readonly class PurgeExpiredApiTokens
{
}
