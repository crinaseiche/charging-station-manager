<?php

declare(strict_types=1);

namespace App\Telemetry;

use App\Api\MeterValueInput;
use App\Entity\ChargingSession;
use App\Enum\SessionStatus;
use App\Message\Telemetry\MeterReadingReported;
use App\Service\SessionConflictException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Accepts one meter reading reported by a charger during a charging session (Task 022, ADR-0019).
 *
 * MySQL decides whether the reading is plausible (the session exists, is active, started before the reading, and the
 * meter did not go below the start reading). The reading is then published to RabbitMQ (telemetry queue, publisher
 * confirms) and stored in DynamoDB by the telemetry consumer: the HTTP request does not wait for DynamoDB, so the
 * answer is 202 Accepted. Readings are monitoring data only: billing keeps using the stop reading.
 *
 * Per-station limit (meter_values, Redis): checked before anything is published, so a misbehaving charger cannot
 * flood the queue. Fails open like the API limit: without Redis, readings are still accepted.
 */
final class MeterValueIngestion
{
    /** A charger clock may run slightly ahead; more than this is refused. */
    public const int MAX_FUTURE_SECONDS = 60;

    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.meter_values')]
        private readonly RateLimiterFactoryInterface $meterValues,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @throws SessionConflictException        the session is not active (409)
     * @throws ValidationFailedException       the reading is not plausible for this session (422)
     * @throws TooManyRequestsHttpException    the station reports too often (429)
     * @throws ServiceUnavailableHttpException RabbitMQ refused or did not confirm the reading (503)
     */
    public function accept(ChargingSession $session, MeterValueInput $input): void
    {
        if (SessionStatus::Active !== $session->getStatus()) {
            throw new SessionConflictException('The charging session is not active: readings are accepted only while it is charging.');
        }
        $stationId = (int) $session->getStation()->getId();
        $this->consumeStationBudget($stationId);

        $measuredAt = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $input->measuredAt);
        \assert(false !== $measuredAt); // the DateTime constraint of MeterValueInput already checked the format
        if ($input->meterWh < $session->getMeterStartWh()) {
            $this->reject('meterWh', sprintf('The meter value must not be lower than the session start reading (%d Wh).', $session->getMeterStartWh()), $input->meterWh);
        }
        if ($measuredAt < $session->getStartedAt()) {
            $this->reject('measuredAt', 'The reading was measured before the session started.', $input->measuredAt);
        }
        if ($measuredAt->getTimestamp() > $this->clock->now()->getTimestamp() + self::MAX_FUTURE_SECONDS) {
            $this->reject('measuredAt', sprintf('The reading is more than %d seconds in the future: check the charger clock.', self::MAX_FUTURE_SECONDS), $input->measuredAt);
        }

        try {
            $this->bus->dispatch(new MeterReadingReported($input->readingId, $stationId, $input->meterWh, $input->measuredAt, (int) $session->getId()));
        } catch (TransportException $e) {
            // The queue is full (reject-publish) or RabbitMQ is unreachable: the charger should resend later.
            throw new ServiceUnavailableHttpException(30, 'Readings cannot be accepted right now. Resend later.', $e);
        }
    }

    private function consumeStationBudget(int $stationId): void
    {
        try {
            $limit = $this->meterValues->create('station-'.$stationId)->consume();
        } catch (LockException|\RedisException $e) {
            $this->logger->warning('Meter value limiter unavailable, reading accepted (fail open).', ['exception' => $e]);

            return;
        }
        if (!$limit->isAccepted()) {
            $retryAfter = max(1, $limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp());
            throw new TooManyRequestsHttpException($retryAfter, sprintf('This station reports too often. Try again in %d seconds.', $retryAfter));
        }
    }

    private function reject(string $field, string $message, int|string $value): never
    {
        throw new ValidationFailedException($value, new ConstraintViolationList([new ConstraintViolation($message, null, [], $value, $field, $value)]));
    }
}
