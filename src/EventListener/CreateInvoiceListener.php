<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Invoice;
use App\Event\PaymentSucceeded;
use App\Repository\InvoiceRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Issues the invoice of a paid session. A listener is a single method for a single event
 * (registered with the #[AsEventListener] attribute); compare PaymentAuditSubscriber.
 *
 * Idempotent: the invoice is only created if the payment has none yet, and the unique payment_id
 * in the database is the final guard against a duplicate.
 */
final class CreateInvoiceListener
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly InvoiceRepository $invoices,
        private readonly ClockInterface $clock,
    ) {
    }

    #[AsEventListener]
    public function onPaymentSucceeded(PaymentSucceeded $event): void
    {
        if (null !== $this->invoices->findForPayment($event->payment)) {
            return;
        }

        $this->entityManager->persist(new Invoice($event->payment, $this->clock->now()));
    }
}
