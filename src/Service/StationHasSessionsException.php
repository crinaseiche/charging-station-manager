<?php

declare(strict_types=1);

namespace App\Service;

final class StationHasSessionsException extends ConflictException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('The charging station has charging sessions and cannot be deleted.', 0, $previous);
    }
}
