<?php

declare(strict_types=1);

namespace App\Telemetry\DynamoDb;

/** A page cursor that was not issued for this station and time range (tampered, truncated or from elsewhere). */
final class InvalidCursorException extends \InvalidArgumentException
{
}
