<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Enum\SessionStatus;
use App\Enum\StationStatus;
use App\Repository\ChargingSessionRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Starting and stopping charging sessions, shared by the API and the web interface.
 *
 * Concurrency:
 * - start() locks the station row (SELECT ... FOR UPDATE, pessimistic) inside a transaction, so two
 *   concurrent starts for one station run one after the other, and StationService::delete() takes the
 *   same lock, so a station cannot be deleted while a session is being created.
 * - stop() uses the optimistic lock (version column): of two concurrent stops, the second one fails.
 */
final class SessionService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ChargingSessionRepository $sessions,
        private readonly CostCalculator $costCalculator,
        private readonly Transactions $transactions,
        private readonly ClockInterface $clock,
        #[Autowire('%app.tariff.price_cents_per_kwh%')]
        private readonly int $priceCentsPerKwh,
        #[Autowire('%app.tariff.currency%')]
        private readonly string $currency,
    ) {
        if ($priceCentsPerKwh < 1 || $priceCentsPerKwh > ChargingSession::MAX_PRICE_CENTS_PER_KWH) {
            throw new \InvalidArgumentException(sprintf('The tariff price must be between 1 and %d cents per kWh.', ChargingSession::MAX_PRICE_CENTS_PER_KWH));
        }
        if (1 !== preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new \InvalidArgumentException('The tariff currency must be a 3-letter uppercase code.');
        }
    }

    /**
     * @throws ValidationFailedException
     * @throws StationNotFoundException
     * @throws SessionConflictException
     */
    public function start(int $stationId, int $meterStartWh): ChargingSession
    {
        $this->assertMeterReading('meterStartWh', $meterStartWh);

        return $this->transactions->run(function () use ($stationId, $meterStartWh): ChargingSession {
            // The lock is held until the commit. A station deleted before this point is simply not found.
            $station = $this->entityManager->find(ChargingStation::class, $stationId, LockMode::PESSIMISTIC_WRITE)
                ?? throw new StationNotFoundException();

            if (StationStatus::Active !== $station->getStatus()) {
                throw new SessionConflictException('The charging station is not active.');
            }
            if (null !== $this->sessions->findActiveForStation($station)) {
                throw new SessionConflictException('The charging station already has an active session.');
            }

            $session = new ChargingSession($station, $meterStartWh, $this->priceCentsPerKwh, $this->currency, $this->clock->now());
            $this->entityManager->persist($session);

            return $session;
        });
    }

    /**
     * Note: when the optimistic lock fails, Doctrine has already closed the entity manager (a failed flush
     * always does), so the caller must end the request; the in-memory session is not reloaded.
     *
     * @throws ValidationFailedException
     * @throws SessionConflictException
     */
    public function stop(ChargingSession $session, int $meterStopWh): void
    {
        $this->assertMeterReading('meterStopWh', $meterStopWh);

        if (SessionStatus::Active !== $session->getStatus()) {
            throw new SessionConflictException('The charging session is already completed.');
        }

        $energyWh = $meterStopWh - $session->getMeterStartWh();
        if ($energyWh < 0) {
            $this->reject('meterStopWh', 'The stop reading must not be lower than the start reading.', $meterStopWh);
        }
        if ($energyWh > ChargingSession::MAX_ENERGY_WH) {
            $this->reject('meterStopWh', sprintf('A session cannot deliver more than %d Wh.', ChargingSession::MAX_ENERGY_WH), $meterStopWh);
        }

        $session->complete($meterStopWh, $this->costCalculator->costCents($energyWh, $session->getPriceCentsPerKwh()), $this->clock->now());

        try {
            $this->entityManager->flush();
        } catch (OptimisticLockException $e) {
            // Someone changed the session after we loaded it (for example a concurrent stop).
            throw new SessionConflictException('The charging session was changed by another request. Reload it and try again.', 0, $e);
        }
    }

    private function assertMeterReading(string $field, int $value): void
    {
        if ($value < 0 || $value > ChargingSession::MAX_METER_WH) {
            $this->reject($field, sprintf('The meter reading must be between 0 and %d Wh.', ChargingSession::MAX_METER_WH), $value);
        }
    }

    private function reject(string $field, string $message, int $value): never
    {
        throw new ValidationFailedException($value, new ConstraintViolationList([new ConstraintViolation($message, null, [], $value, $field, $value)]));
    }
}
