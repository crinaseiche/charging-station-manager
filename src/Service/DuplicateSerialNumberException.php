<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Thrown when the database rejects a station because its serial number is already taken
 * (a concurrent request won the race after validation had passed).
 */
final class DuplicateSerialNumberException extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('A charging station with this serial number already exists.', 0, $previous);
    }
}
