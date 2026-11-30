<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Entity\Invoice;
use App\Entity\Payment;
use App\Enum\PaymentStatus;
use App\Enum\StationStatus;
use App\Event\PaymentSucceeded;
use App\EventSubscriber\PaymentMessageFailureSubscriber;
use App\Message\ProcessPayment;
use App\Payment\PaymentRequest;
use App\Payment\SimulatedPaymentProvider;
use App\Payment\TemporaryPaymentException;
use App\Service\PaymentService;
use App\Service\SessionService;
use App\Service\Transactions;
use App\Tests\Support\CleansDatabase;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Payment processing against the MySQL test database. The Messenger transport is in memory in the
 * test environment: a test sees the queued messages and decides when a "worker" handles them.
 */
final class PaymentServiceTest extends KernelTestCase
{
    use CleansDatabase;
    use ClockSensitiveTrait;

    private EntityManagerInterface $entityManager;
    private PaymentService $payments;
    private SessionService $sessions;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->payments = self::getContainer()->get(PaymentService::class);
        $this->sessions = self::getContainer()->get(SessionService::class);
        $this->cleanDatabase($this->entityManager->getConnection());
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    /** Hands every queued message to its handler, like `messenger:consume` does (without the retry logic). */
    private function runWorkerOnce(): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $transport = $this->transport();
        $envelopes = $transport->getSent();
        $transport->reset();

        foreach ($envelopes as $envelope) {
            // A ReceivedStamp tells the bus the message comes from a transport: handle it, do not send it again.
            $bus->dispatch($envelope->with(new ReceivedStamp('async')));
        }
    }

    /** A completed session of 25.5 kWh (893 cents) on a station with the given serial number. */
    private function completedSession(string $serial = 'SN-PAY-1', int $stopWh = 25_500): ChargingSession
    {
        $station = new ChargingStation('Pay Station', $serial, '1 Example Street', 22.5, StationStatus::Active);
        $this->entityManager->persist($station);
        $this->entityManager->flush();

        $session = $this->sessions->start((int) $station->getId(), 0);
        $this->sessions->stop($session, $stopWh);
        $this->entityManager->clear();

        return $this->entityManager->find(ChargingSession::class, $session->getId()) ?? throw new \LogicException();
    }

    private function onlyPayment(): Payment
    {
        $this->entityManager->clear();
        $payment = $this->entityManager->getRepository(Payment::class)->findOneBy([]);
        self::assertInstanceOf(Payment::class, $payment);

        return $payment;
    }

    private function invoiceCount(): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM invoice');
    }

    // ---- creating the payment when a session stops ---------------------------------------

    public function testStoppingASessionCreatesAPendingPaymentAndQueuesExactlyOneMessage(): void
    {
        $session = $this->completedSession();

        $payment = $this->onlyPayment();
        self::assertSame(PaymentStatus::Pending, $payment->getStatus());
        self::assertSame(893, $payment->getAmountCents());
        self::assertSame('EUR', $payment->getCurrency());
        self::assertSame($session->getId(), $payment->getSession()->getId());
        self::assertSame('session-'.$session->getId(), $payment->getIdempotencyKey());

        $sent = $this->transport()->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(ProcessPayment::class, $message);
        self::assertSame($payment->getId(), $message->paymentId);
    }

    public function testASessionThatCostsNothingNeedsNoPayment(): void
    {
        $this->completedSession('SN-FREE', 0);

        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM payment'));
        self::assertCount(0, $this->transport()->getSent());
    }

    public function testAPaymentMessageThatIsRolledBackWithTheSessionIsNeverQueued(): void
    {
        $session = $this->completedSession();
        $this->transport()->reset();

        // A second payment for the same session violates the unique session_id: the whole transaction
        // is rolled back, so no message may stay in the queue.
        try {
            self::getContainer()->get(Transactions::class)->run(function () use ($session): void {
                $this->payments->request($session, 100, 'EUR');
            });
            self::fail('A second payment for one session must be refused.');
        } catch (UniqueConstraintViolationException) {
        }

        self::assertSame(1, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM payment'));
    }

    // ---- processing ----------------------------------------------------------------------

    public function testTheWorkerHandlesTheMessageAndTheInvoiceIsIssued(): void
    {
        $this->completedSession();

        $this->runWorkerOnce();

        $payment = $this->onlyPayment();
        self::assertSame(PaymentStatus::Succeeded, $payment->getStatus());
        self::assertSame(1, $payment->getAttempts());
        self::assertStringStartsWith('SIM-', (string) $payment->getProviderReference());
        self::assertSame(1, $this->invoiceCount());
        $invoice = $this->entityManager->getRepository(Invoice::class)->findOneBy([]);
        self::assertInstanceOf(Invoice::class, $invoice);
        self::assertSame(sprintf('INV-%06d', $payment->getId()), $invoice->getNumber());
        self::assertSame(893, $invoice->getAmountCents());
    }

    public function testProcessingTheSamePaymentAgainChangesNothing(): void
    {
        $this->completedSession();
        $this->runWorkerOnce();
        $paymentId = (int) $this->onlyPayment()->getId();
        $reference = $this->onlyPayment()->getProviderReference();

        // At-least-once delivery: the same message arrives again, several times.
        $this->payments->process($paymentId);
        $this->payments->process($paymentId);

        $payment = $this->onlyPayment();
        self::assertSame(1, $payment->getAttempts(), 'the provider is not charged again');
        self::assertSame($reference, $payment->getProviderReference());
        self::assertSame(1, $this->invoiceCount(), 'no second invoice');
    }

    public function testTheInvoiceListenerIsIdempotent(): void
    {
        $this->completedSession();
        $this->runWorkerOnce();
        $payment = $this->entityManager->getRepository(Payment::class)->findOneBy([]);
        self::assertInstanceOf(Payment::class, $payment);

        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $dispatcher->dispatch(new PaymentSucceeded($payment));
        $dispatcher->dispatch(new PaymentSucceeded($payment));
        $this->entityManager->flush();

        self::assertSame(1, $this->invoiceCount());
    }

    public function testAnUnknownPaymentIsIgnored(): void
    {
        $this->payments->process(999_999);

        $this->addToAssertionCount(1); // no exception: a message for a vanished row must not retry forever
    }

    // ---- simulated scenarios -------------------------------------------------------------

    public function testATemporaryFailureIsRecordedAndThrownSoMessengerRetries(): void
    {
        $this->completedSession('SN-PAY-FLAKY-1');
        $paymentId = (int) $this->onlyPayment()->getId();

        foreach ([1, 2] as $attempt) {
            try {
                $this->payments->process($paymentId);
                self::fail('Attempt '.$attempt.' must fail temporarily.');
            } catch (TemporaryPaymentException) {
            }
            $payment = $this->onlyPayment();
            self::assertSame($attempt, $payment->getAttempts(), 'the attempt counter is saved although the message failed');
            self::assertSame(PaymentStatus::Pending, $payment->getStatus());
            self::assertSame('The provider timed out (simulated).', $payment->getFailureReason());
        }

        $this->payments->process($paymentId); // the third attempt succeeds
        $payment = $this->onlyPayment();
        self::assertSame(PaymentStatus::Succeeded, $payment->getStatus());
        self::assertSame(3, $payment->getAttempts());
        self::assertNull($payment->getFailureReason());
        self::assertSame(1, $this->invoiceCount());
    }

    public function testADeclinedPaymentIsFinalAndGetsNoInvoice(): void
    {
        $this->completedSession('SN-PAY-DECLINE-1');

        $this->runWorkerOnce(); // no exception: a decline is a business result, not a technical failure

        $payment = $this->onlyPayment();
        self::assertSame(PaymentStatus::Declined, $payment->getStatus());
        self::assertSame('The card was declined (simulated).', $payment->getFailureReason());
        self::assertSame(0, $this->invoiceCount());

        $this->payments->process((int) $payment->getId());
        self::assertSame(1, $this->onlyPayment()->getAttempts(), 'a declined payment is never tried again');
    }

    public function testWhenAllRetriesAreUsedUpThePaymentFailsAndCanBeRetriedLater(): void
    {
        $this->completedSession('SN-PAY-DOWN-1');
        $paymentId = (int) $this->onlyPayment()->getId();
        $subscriber = self::getContainer()->get(PaymentMessageFailureSubscriber::class);
        $message = new ProcessPayment($paymentId);

        // The first attempt and three retries all fail temporarily (the provider is "down").
        // After each failure the worker dispatches WorkerMessageFailedEvent; it calls setForRetry()
        // while retries are left, and does not after the last attempt. The subscriber is called directly
        // because Messenger's own retry listener would otherwise re-queue these hand-made events.
        foreach ([1, 2, 3, 4] as $attempt) {
            try {
                $this->payments->process($paymentId);
                self::fail('Attempt '.$attempt.' must fail temporarily.');
            } catch (TemporaryPaymentException $e) {
                $event = new WorkerMessageFailedEvent(new Envelope($message), 'async', $e);
                if ($attempt < 4) {
                    $event->setForRetry();
                }
                $subscriber->onMessageFailed($event);
            }

            $expected = $attempt < 4 ? PaymentStatus::Pending : PaymentStatus::Failed;
            self::assertSame($expected, $this->onlyPayment()->getStatus(), 'after attempt '.$attempt);
        }

        self::assertSame(4, $this->onlyPayment()->getAttempts());
        // The last provider reason is kept; the technical error of the worker is never stored.
        self::assertSame('The provider is unavailable (simulated).', $this->onlyPayment()->getFailureReason());

        // An operator retries the message from the failure transport (messenger:failed:retry): attempt 5 succeeds.
        // While it runs the payment is pending again (see testAReplayedFailedPaymentIsPendingAgainWhileItIsRetried).
        $this->payments->process($paymentId);
        $payment = $this->onlyPayment();
        self::assertSame(PaymentStatus::Succeeded, $payment->getStatus());
        self::assertSame(5, $payment->getAttempts());
        self::assertSame(1, $this->invoiceCount());
    }

    /**
     * @return iterable<string, array{string, PaymentStatus}>
     */
    public static function scenarios(): iterable
    {
        yield 'normal station succeeds' => ['SN-NORMAL', PaymentStatus::Succeeded];
        yield 'decline marker is case-insensitive' => ['sn-pay-decline', PaymentStatus::Declined];
    }

    #[DataProvider('scenarios')]
    public function testTheScenarioComesFromTheSerialNumber(string $serial, PaymentStatus $expected): void
    {
        $this->completedSession($serial);

        $this->runWorkerOnce();

        self::assertSame($expected, $this->onlyPayment()->getStatus());
    }

    public function testAReplayedFailedPaymentIsPendingAgainWhileItIsRetried(): void
    {
        $this->completedSession('SN-PAY-DOWN-2');
        $payment = $this->onlyPayment();
        $payment->markFailed('gave up', new \DateTimeImmutable());
        $this->entityManager->flush();
        $this->entityManager->clear();

        // Attempt 1 of a replay still fails (the provider is down until attempt 5): the status must not stay "failed".
        try {
            $this->payments->process((int) $payment->getId());
            self::fail('The provider is down.');
        } catch (TemporaryPaymentException) {
        }

        self::assertSame(PaymentStatus::Pending, $this->onlyPayment()->getStatus());
    }

    public function testMarkingAPaymentFailedWorksEvenWhenTheEntityManagerIsClosed(): void
    {
        $this->completedSession('SN-PAY-DOWN-3');
        $paymentId = (int) $this->onlyPayment()->getId();
        $this->entityManager->close(); // what a failed flush does

        $this->payments->markFailed($paymentId);

        $status = $this->entityManager->getConnection()->fetchOne('SELECT status FROM payment WHERE id = ?', [$paymentId]);
        $reason = $this->entityManager->getConnection()->fetchOne('SELECT failure_reason FROM payment WHERE id = ?', [$paymentId]);
        self::assertSame('failed', $status);
        self::assertSame('Payment processing failed after all retries.', $reason, 'a public reason, never the technical error');
    }

    public function testRequestingAPaymentOutsideATransactionIsRefused(): void
    {
        $session = $this->completedSession('SN-PAY-TX');

        $this->expectException(\LogicException::class);
        $this->payments->request($session, 100, 'EUR');
    }

    public function testTheSimulatedProviderCanBeBuiltInProductionSoReadOnlyFeaturesKeepWorking(): void
    {
        // Regression: the constructor used to throw in prod, which made every service that depends on the
        // payment provider (SessionService and so all session endpoints, also the read-only ones) fail to build.
        self::assertInstanceOf(SimulatedPaymentProvider::class, new SimulatedPaymentProvider('prod'));
    }

    public function testTheSimulatedProviderNeverDecidesAPaymentInProduction(): void
    {
        $provider = new SimulatedPaymentProvider('prod');

        $this->expectException(\LogicException::class);
        $provider->charge(new PaymentRequest('session-1', 100, 'EUR', 'SN-OK', 1));
    }

    public function testTheSimulatedProviderChargesOutsideProduction(): void
    {
        foreach (['dev', 'test'] as $environment) {
            $receipt = (new SimulatedPaymentProvider($environment))->charge(new PaymentRequest('session-1', 100, 'EUR', 'SN-OK', 1));
            self::assertStringStartsWith('SIM-', $receipt->reference);
        }
    }

    public function testTimestampsOfPaymentsAndInvoicesComeFromTheInjectedClock(): void
    {
        $at = '2026-03-04 05:06:07';
        self::mockTime($at.' UTC');
        $this->completedSession('SN-CLOCK-OK');

        $payment = $this->onlyPayment();
        self::assertSame($at, $payment->getCreatedAt()->format('Y-m-d H:i:s'), 'created by the stop request');

        self::mockTime('2026-03-04 05:16:07 UTC'); // ten minutes later, when the worker handles the message
        $this->runWorkerOnce();

        $payment = $this->onlyPayment();
        self::assertSame('2026-03-04 05:16:07', $payment->getUpdatedAt()->format('Y-m-d H:i:s'), 'updated by the worker');
        self::assertSame($at, $payment->getCreatedAt()->format('Y-m-d H:i:s'));
        $invoice = $this->entityManager->getRepository(Invoice::class)->findOneBy([]);
        self::assertInstanceOf(Invoice::class, $invoice);
        self::assertSame('2026-03-04 05:16:07', $invoice->getIssuedAt()->format('Y-m-d H:i:s'));
    }

    public function testTheFailedTimestampComesFromTheInjectedClock(): void
    {
        $this->completedSession('SN-CLOCK-FAIL');
        $paymentId = (int) $this->onlyPayment()->getId();
        self::mockTime('2031-01-02 03:04:05 UTC');

        $this->payments->markFailed($paymentId);

        self::assertSame('2031-01-02 03:04:05', $this->entityManager->getConnection()->fetchOne('SELECT updated_at FROM payment WHERE id = ?', [$paymentId]));
    }
}
