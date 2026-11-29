<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\ProcessPayment;
use App\Service\PaymentService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Worker side of the payment: one message, one call. All rules (idempotency, retries, events)
 * live in PaymentService so they can be tested without a worker.
 */
#[AsMessageHandler]
final class ProcessPaymentHandler
{
    public function __construct(private readonly PaymentService $payments)
    {
    }

    public function __invoke(ProcessPayment $message): void
    {
        $this->payments->process($message->paymentId);
    }
}
