<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Entity\ChargingSession;
use App\Enum\SessionStatus;
use App\Repository\ChargingSessionRepository;
use App\Telemetry\MeterValueIngestion;
use AsyncAws\Core\Exception\Exception as AwsException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Read model of the live session monitoring (Task 022, ADR-0019): the session from MySQL (the source of truth),
 * its readings from DynamoDB. Readings never change billing; the stop-vs-last-reading comparison is informational.
 */
final class SessionMonitoring
{
    /** An active session whose last reading (or start, without readings) is older than this is flagged. */
    public const int STALE_AFTER_SECONDS = 120;
    /** Chart points per session; the newest are kept. */
    public const int CHART_LIMIT = 500;
    /** Rows of the history table. */
    public const int HISTORY_LIMIT = 50;

    public function __construct(
        private readonly SessionReadings $readings,
        private readonly ChargingSessionRepository $sessions,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @throws TelemetryUnavailableException the store is unreachable, failing or throttling (a retry can fix it)
     * @throws AwsException                  anything else: a bug or misconfiguration (e.g. a missing table)
     */
    public function forSession(ChargingSession $session): SessionMonitor
    {
        $now = $this->clock->now();
        $active = SessionStatus::Active === $session->getStatus();
        // A charger clock may run ahead (accepted up to 60 s), so the window reaches that far past the end.
        $to = ($active ? $now : ($session->getEndedAt() ?? $now))->modify(sprintf('+%d seconds', MeterValueIngestion::MAX_FUTURE_SECONDS));
        try {
            $readings = $this->readings->forSession((int) $session->getStation()->getId(), (int) $session->getId(), $session->getStartedAt(), $to, self::CHART_LIMIT);
        } catch (AwsException $e) {
            throw TelemetryUnavailableException::isTransient($e) ? TelemetryUnavailableException::from($e) : $e;
        }

        $start = $session->getMeterStartWh();
        $latest = [] === $readings ? null : $readings[array_key_last($readings)];
        $previous = \count($readings) > 1 ? $readings[\count($readings) - 2] : null;
        $age = null === $latest ? null : $this->secondsSince($latest['measuredAt']);

        $comparison = null;
        if (!$active && null !== $latest && null !== $session->getMeterStopWh()) {
            $comparison = ['meterStopWh' => $session->getMeterStopWh(), 'lastReadingWh' => $latest['meterWh'], 'differenceWh' => $session->getMeterStopWh() - $latest['meterWh']];
        }

        return new SessionMonitor(
            sessionId: (int) $session->getId(),
            status: $session->getStatus()->value,
            meterStartWh: $start,
            latestMeterWh: $latest['meterWh'] ?? null,
            latestAt: $latest['measuredAt'] ?? null,
            energySoFarWh: null === $latest ? null : $latest['meterWh'] - $start,
            powerKw: $active && null !== $latest && null !== $previous ? self::powerKw($previous, $latest) : null,
            secondsSinceLastReading: $age,
            stale: $active && $this->isStale($age, $session),
            series: array_map(static fn (array $r): array => ['t' => $r['measuredAt'], 'kWh' => round(($r['meterWh'] - $start) / 1000, 3)], $readings),
            readings: \array_slice(array_reverse($readings), 0, self::HISTORY_LIMIT),
            comparison: $comparison,
        );
    }

    /**
     * Active sessions from MySQL, each with its latest reading from DynamoDB (one BatchGetItem per 100 stations).
     * A station's LATEST item counts only if it belongs to THIS session: after a new session starts on the same
     * station, the previous session's last reading must not be shown as the new one's.
     */
    /**
     * Never fails because of the telemetry store: its core data (the active sessions) comes from MySQL. A
     * non-transient store error (e.g. a missing table) is a misconfiguration: logged as an error, shown as unavailable.
     */
    public function activeOverview(): LiveOverview
    {
        $sessions = $this->sessions->activeWithStations();
        $available = true;
        $latest = [];
        try {
            $latest = $this->readings->latestForStations(array_map(static fn (ChargingSession $s): int => (int) $s->getStation()->getId(), $sessions));
        } catch (AwsException $e) {
            if (!TelemetryUnavailableException::isTransient($e)) {
                $this->logger->error('Telemetry read failed for the live overview.', ['exception' => $e]);
            }
            $available = false;
        }

        $rows = [];
        foreach ($sessions as $session) {
            $reading = $latest[(int) $session->getStation()->getId()] ?? null;
            if (null !== $reading && $reading['sessionId'] !== $session->getId()) {
                $reading = null;
            }
            $age = null === $reading ? null : $this->secondsSince($reading['measuredAt']);
            $rows[] = new LiveSessionRow(
                sessionId: (int) $session->getId(),
                stationId: (int) $session->getStation()->getId(),
                stationName: $session->getStation()->getName(),
                startedAt: $session->getStartedAt()->format(\DATE_ATOM),
                meterStartWh: $session->getMeterStartWh(),
                latestMeterWh: $reading['meterWh'] ?? null,
                latestAt: $reading['measuredAt'] ?? null,
                energySoFarWh: null === $reading ? null : $reading['meterWh'] - $session->getMeterStartWh(),
                secondsSinceLastReading: $age,
                stale: $available && $this->isStale($age, $session),
            );
        }

        return new LiveOverview($rows, $available);
    }

    private function secondsSince(string $measuredAt): int
    {
        return max(0, $this->clock->now()->getTimestamp() - (new \DateTimeImmutable($measuredAt))->getTimestamp());
    }

    private function isStale(?int $age, ChargingSession $session): bool
    {
        return ($age ?? $this->clock->now()->getTimestamp() - $session->getStartedAt()->getTimestamp()) > self::STALE_AFTER_SECONDS;
    }

    /**
     * Average power between the last two readings: Wh over seconds, times 3600 / 1000 for kW.
     *
     * @param array{meterWh: int, measuredAt: string} $previous
     * @param array{meterWh: int, measuredAt: string} $latest
     */
    private static function powerKw(array $previous, array $latest): ?float
    {
        $seconds = (new \DateTimeImmutable($latest['measuredAt']))->getTimestamp() - (new \DateTimeImmutable($previous['measuredAt']))->getTimestamp();

        return $seconds > 0 ? round(($latest['meterWh'] - $previous['meterWh']) * 3.6 / $seconds, 2) : null;
    }
}
