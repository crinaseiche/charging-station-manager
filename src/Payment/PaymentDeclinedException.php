<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * A failure that retrying cannot fix (the provider refused the payment).
 */
final class PaymentDeclinedException extends \RuntimeException
{
}
