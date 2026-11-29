<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\Invoice;
use App\Entity\Payment;
use App\Enum\PaymentStatus;
use OpenApi\Attributes as OA;

/**
 * Response representation of the payment of a session. Money is in integer cents.
 */
final readonly class PaymentView
{
    public function __construct(
        #[OA\Property(description: 'pending: waiting for the worker or for a retry; succeeded; declined: refused for good; failed: retries used up (an operator can retry it).')]
        public PaymentStatus $status,
        public int $amountCents,
        #[OA\Property(example: 'EUR')]
        public string $currency,
        #[OA\Property(description: 'How many times the worker tried to charge the provider.')]
        public int $attempts,
        public ?string $providerReference,
        #[OA\Property(description: 'Why the last attempt failed; null after a success.')]
        public ?string $failureReason,
        #[OA\Property(description: 'Present once the payment has succeeded.')]
        public ?InvoiceView $invoice,
    ) {
    }

    public static function fromEntity(Payment $payment, ?Invoice $invoice): self
    {
        return new self(
            $payment->getStatus(),
            $payment->getAmountCents(),
            $payment->getCurrency(),
            $payment->getAttempts(),
            $payment->getProviderReference(),
            $payment->getFailureReason(),
            null === $invoice ? null : InvoiceView::fromEntity($invoice),
        );
    }
}
