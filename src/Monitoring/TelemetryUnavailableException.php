<?php

declare(strict_types=1);

namespace App\Monitoring;

use AsyncAws\Core\Exception\Exception as AwsException;
use AsyncAws\Core\Exception\Http\NetworkException;
use AsyncAws\Core\Exception\Http\ServerException;
use AsyncAws\DynamoDb\Exception\ProvisionedThroughputExceededException;
use AsyncAws\DynamoDb\Exception\RequestLimitExceededException;
use AsyncAws\DynamoDb\Exception\ThrottlingException;

/**
 * The telemetry store cannot answer right now, and a retry can fix it (unreachable, 5xx, throttled). The monitoring
 * pages keep working without readings; JSON endpoints answer 503. Anything else (a missing table, an invalid request)
 * is a bug or misconfiguration and is not wrapped: it stays a logged 500.
 */
final class TelemetryUnavailableException extends \RuntimeException
{
    public static function isTransient(\Throwable $e): bool
    {
        return $e instanceof NetworkException || $e instanceof ServerException || $e instanceof ThrottlingException
            || $e instanceof ProvisionedThroughputExceededException || $e instanceof RequestLimitExceededException;
    }

    public static function from(AwsException $e): self
    {
        return new self('The telemetry store is unavailable. Try again later.', 0, $e);
    }
}
