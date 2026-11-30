<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * A failure that may go away (timeout, provider down). Messenger retries the message with a growing delay.
 */
final class TemporaryPaymentException extends \RuntimeException
{
}
