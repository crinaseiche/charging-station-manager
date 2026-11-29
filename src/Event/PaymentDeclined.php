<?php

declare(strict_types=1);

namespace App\Event;

use App\Entity\Payment;
use Symfony\Contracts\EventDispatcher\Event;

final class PaymentDeclined extends Event
{
    public function __construct(public readonly Payment $payment)
    {
    }
}
