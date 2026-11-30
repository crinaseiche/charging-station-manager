<?php

declare(strict_types=1);

namespace App\Event;

use App\Entity\Payment;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched inside the payment transaction when a payment has just succeeded.
 * Listeners that write to the database take part in that transaction.
 */
final class PaymentSucceeded extends Event
{
    public function __construct(public readonly Payment $payment)
    {
    }
}
