<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Message\ProcessPayment;
use App\Service\PaymentService;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * Reacts to a Messenger worker event: when a payment message failed and will NOT be retried
 * (all retries used up), the payment is marked failed before the message goes to the failure transport.
 */
final class PaymentMessageFailureSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [WorkerMessageFailedEvent::class => 'onMessageFailed'];
    }

    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();

        if (!$message instanceof ProcessPayment || $event->willRetry()) {
            return;
        }

        // The technical error goes to the log, never to the payment (it is shown to API clients).
        $this->logger->error('Payment message failed for good.', ['payment' => $message->paymentId, 'exception' => $event->getThrowable()]);

        try {
            $this->payments->markFailed($message->paymentId);
        } catch (\Throwable $e) {
            // A subscriber must not break the worker: the message still has to reach the failure transport.
            $this->logger->critical('Could not mark the payment as failed.', ['payment' => $message->paymentId, 'exception' => $e]);
        }
    }
}
