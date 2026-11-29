<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Asks the worker to process one payment. It carries only the id: the handler loads the current state
 * from the database, so a delayed, repeated or retried message can never act on stale data.
 */
final readonly class ProcessPayment
{
    public function __construct(public int $paymentId)
    {
    }
}
