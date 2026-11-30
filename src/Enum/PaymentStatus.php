<?php

declare(strict_types=1);

namespace App\Enum;

enum PaymentStatus: string
{
    /** Waiting for the worker, or waiting for the next retry after a temporary failure. */
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    /** The provider refused the payment for good (final, never retried). */
    case Declined = 'declined';
    /** All retries are used up. The message is in the failure transport and can be retried by an operator. */
    case Failed = 'failed';

    /** A final payment is never processed again, even if its message is delivered twice. */
    public function isFinal(): bool
    {
        return self::Succeeded === $this || self::Declined === $this;
    }
}
