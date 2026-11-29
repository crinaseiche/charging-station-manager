<?php

declare(strict_types=1);

namespace App\Service;

/**
 * A session cannot be started or stopped in the current state (the message says why).
 */
final class SessionConflictException extends ConflictException
{
}
