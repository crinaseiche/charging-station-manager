<?php

declare(strict_types=1);

namespace App\Payment;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Deterministic fake provider. No network, no randomness: the behaviour comes from the serial number
 * of the station that delivered the energy, so every scenario can be reproduced on demand.
 *
 * | serial number contains | behaviour                                                                    |
 * |------------------------|------------------------------------------------------------------------------|
 * | (anything else)        | succeeds on the first attempt                                                |
 * | PAY-FLAKY              | temporary failure on attempts 1 and 2, success on attempt 3 (retry + backoff)|
 * | PAY-DECLINE            | declined for good on attempt 1 (permanent failure)                           |
 * | PAY-DOWN               | temporary failure on attempts 1-4: the 3 retries are used up and the message |
 * |                        | lands in the failure transport; after `messenger:failed:retry` (attempt 5)   |
 * |                        | it succeeds                                                                  |
 */
final class SimulatedPaymentProvider implements PaymentProvider
{
    public function __construct(#[Autowire('%kernel.environment%')] private readonly string $environment)
    {
        // Deliberately NOT checked here: the container builds this object for every request that needs
        // SessionService (it depends on PaymentService, which depends on this provider), so a throwing
        // constructor would make even the read-only session endpoints fail in production.
    }

    public function charge(PaymentRequest $request): PaymentReceipt
    {
        // The behaviour comes from a user-editable serial number: it must never decide real payments.
        // The guard sits at the moment of the charge, so reading sessions works in every environment but
        // no simulated payment can ever be decided in production.
        if ('prod' === $this->environment) {
            throw new \LogicException('The simulated payment provider must not be used in the production environment.');
        }

        $scenario = strtoupper($request->scenario);

        if (str_contains($scenario, 'PAY-DECLINE')) {
            throw new PaymentDeclinedException('The card was declined (simulated).');
        }
        if (str_contains($scenario, 'PAY-FLAKY') && $request->attempt < 3) {
            throw new TemporaryPaymentException('The provider timed out (simulated).');
        }
        if (str_contains($scenario, 'PAY-DOWN') && $request->attempt < 5) {
            throw new TemporaryPaymentException('The provider is unavailable (simulated).');
        }

        // Derived from the idempotency key only: repeating a charge gives the same reference, as a real
        // provider returns the original result for a repeated idempotency key.
        return new PaymentReceipt('SIM-'.strtoupper(substr(hash('sha256', $request->idempotencyKey), 0, 12)));
    }
}
