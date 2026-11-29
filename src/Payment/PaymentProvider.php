<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * The boundary to an external payment provider. Only a simulation exists; a real provider
 * would be another implementation of this interface.
 */
interface PaymentProvider
{
    /**
     * @throws TemporaryPaymentException the provider is temporarily unavailable: retry later
     * @throws PaymentDeclinedException  the provider refused the payment: do not retry
     */
    public function charge(PaymentRequest $request): PaymentReceipt;
}
