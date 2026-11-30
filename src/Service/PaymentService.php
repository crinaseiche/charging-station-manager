<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ChargingSession;
use App\Entity\Payment;
use App\Enum\PaymentStatus;
use App\Event\PaymentDeclined;
use App\Event\PaymentSucceeded;
use App\Message\ProcessPayment;
use App\Payment\PaymentDeclinedException;
use App\Payment\PaymentProvider;
use App\Payment\PaymentRequest;
use App\Payment\TemporaryPaymentException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Creating and processing payments.
 *
 * Reliable dispatch: request() runs inside the transaction that completes the session. The Messenger
 * Doctrine transport writes its message with the same database connection, so the payment row and the
 * queue message are committed together or not at all (a transactional outbox without extra tables).
 *
 * At-least-once delivery: Messenger may deliver a message more than once, so process() is idempotent.
 */
final class PaymentService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Transactions $transactions,
        private readonly PaymentProvider $provider,
        private readonly MessageBusInterface $bus,
        private readonly EventDispatcherInterface $events,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Creates the pending payment of a completed session and queues its processing.
     * Must be called inside a transaction (SessionService does).
     */
    public function request(ChargingSession $session, int $amountCents, string $currency): Payment
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('PaymentService::request() must run inside the transaction that completes the session.');
        }

        $payment = new Payment($session, $amountCents, $currency, $this->clock->now());
        $this->entityManager->persist($payment);
        $this->entityManager->flush(); // assigns the id the message needs

        $this->bus->dispatch(new ProcessPayment((int) $payment->getId()));

        return $payment;
    }

    /**
     * Processes one payment. Safe to call any number of times for the same payment:
     * - the payment row is locked (SELECT ... FOR UPDATE), so two workers cannot process it at once;
     * - a payment that is already succeeded or declined is left alone;
     * - the provider receives the same idempotency key on every attempt.
     *
     * A temporary provider failure is recorded and then re-thrown AFTER the transaction has committed,
     * so Messenger retries the message while the attempt counter is already saved.
     *
     * @throws TemporaryPaymentException
     */
    public function process(int $paymentId): void
    {
        $temporaryFailure = null;

        $this->transactions->run(function () use ($paymentId, &$temporaryFailure): void {
            $payment = $this->entityManager->find(Payment::class, $paymentId, LockMode::PESSIMISTIC_WRITE);
            if (null === $payment || $payment->getStatus()->isFinal()) {
                return;
            }

            $attempt = $payment->startAttempt($this->clock->now());

            try {
                $receipt = $this->provider->charge(new PaymentRequest(
                    $payment->getIdempotencyKey(),
                    $payment->getAmountCents(),
                    $payment->getCurrency(),
                    $payment->getSession()->getStation()->getSerialNumber(),
                    $attempt,
                ));
            } catch (PaymentDeclinedException $e) {
                $payment->markDeclined($e->getMessage(), $this->clock->now());
                $this->events->dispatch(new PaymentDeclined($payment));

                return;
            } catch (TemporaryPaymentException $e) {
                $payment->recordTemporaryFailure($e->getMessage(), $this->clock->now());
                $temporaryFailure = $e;

                return;
            }

            $payment->markSucceeded($receipt->reference, $this->clock->now());
            // The invoice listener runs now, inside this transaction.
            $this->events->dispatch(new PaymentSucceeded($payment));
        });

        if (null !== $temporaryFailure) {
            throw $temporaryFailure;
        }
    }

    /**
     * Called when Messenger gives up on a payment message (retries exhausted).
     *
     * A single SQL statement on purpose: the failure that exhausted the retries may have closed the
     * EntityManager (a failed flush does that), and this must still work. The public reason never contains
     * the technical error (it is logged by the caller); a provider reason saved earlier is kept.
     */
    public function markFailed(int $paymentId): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE payment SET status = :failed, failure_reason = COALESCE(failure_reason, :reason), updated_at = :now WHERE id = :id AND status = :pending',
            [
                'failed' => PaymentStatus::Failed->value,
                'reason' => 'Payment processing failed after all retries.',
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                'id' => $paymentId,
                'pending' => PaymentStatus::Pending->value,
            ],
        );
    }
}
