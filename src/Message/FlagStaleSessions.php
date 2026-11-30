<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Produced by the scheduler every few minutes: "look for sessions that have been active for too long".
 */
final readonly class FlagStaleSessions
{
}
