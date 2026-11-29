<?php

declare(strict_types=1);

namespace App\Payment;

final readonly class PaymentRequest
{
    public function __construct(
        /** Identifies the payment for the provider: the same key means the same charge. */
        public string $idempotencyKey,
        public int $amountCents,
        public string $currency,
        /** What the simulation looks at to pick its behaviour (the serial number of the station). */
        public string $scenario,
        /** 1 for the first attempt, 2 for the first retry, and so on. */
        public int $attempt,
    ) {
    }
}
