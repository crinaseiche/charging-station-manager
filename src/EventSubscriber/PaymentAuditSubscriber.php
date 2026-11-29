<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Event\PaymentDeclined;
use App\Event\PaymentSucceeded;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Writes an audit line for every payment outcome. A subscriber declares all the events it handles
 * in one place (getSubscribedEvents), unlike a listener which handles one; both are registered
 * automatically by autoconfiguration.
 */
final class PaymentAuditSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            PaymentSucceeded::class => 'onSucceeded',
            PaymentDeclined::class => 'onDeclined',
        ];
    }

    public function onSucceeded(PaymentSucceeded $event): void
    {
        $this->logger->info('Payment succeeded.', [
            'payment' => $event->payment->getId(),
            'reference' => $event->payment->getProviderReference(),
            'amount_cents' => $event->payment->getAmountCents(),
            'attempts' => $event->payment->getAttempts(),
        ]);
    }

    public function onDeclined(PaymentDeclined $event): void
    {
        $this->logger->warning('Payment declined.', [
            'payment' => $event->payment->getId(),
            'reason' => $event->payment->getFailureReason(),
        ]);
    }
}
