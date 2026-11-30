<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ChargingSession;
use App\Repository\ChargingSessionRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Finds charging sessions that have been active for unusually long (a forgotten stop, a lost connection)
 * and FLAGS them for operator review. It never stops or changes a session itself: stopping needs a meter
 * reading that only a person or the charge point can supply.
 *
 * Concurrency: the flag is written with ONE conditional UPDATE (`... WHERE id IN (...) AND status = 'active'
 * AND stale_flagged_at IS NULL`) that does not touch the optimistic-lock `version` column. So
 * - an operator who stops a session at the same moment is not disturbed (no version change, no spurious 409);
 * - a second run (another worker, a manual run) cannot flag twice or fail: the condition is evaluated by the
 *   database, atomically, per row;
 * - a session that was stopped after it was selected is simply not updated.
 */
final class StaleSessionDetector
{
    /** Sessions flagged per run; the next run (or a manual one) continues with the rest. */
    public const BATCH_SIZE = 500;

    public function __construct(
        private readonly ChargingSessionRepository $sessions,
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        #[Autowire('%app.session.stale_after_hours%')]
        private readonly int $defaultHours,
    ) {
    }

    /**
     * @param int|null $hours  how long a session may stay active before it counts as stale (default: configuration)
     * @param bool     $dryRun report what would be flagged without changing anything
     *
     * @return StaleFlagResult the candidates of this run (at most BATCH_SIZE) and how many rows were really flagged
     *                         (0 in a dry run, where nothing is changed)
     */
    public function flagStaleSessions(?int $hours = null, bool $dryRun = false): StaleFlagResult
    {
        $hours ??= $this->defaultHours;
        if ($hours < 1 || $hours > 24 * 365) {
            throw new \InvalidArgumentException('The stale threshold must be between 1 and 8760 hours.');
        }

        $now = $this->clock->now();
        $candidates = $this->sessions->findStaleCandidates($now->modify(sprintf('-%d hours', $hours)), self::BATCH_SIZE);

        if ($dryRun || [] === $candidates) {
            return new StaleFlagResult($candidates, 0);
        }

        $flagged = $this->connection->executeStatement(
            "UPDATE charging_session SET stale_flagged_at = :now WHERE id IN (:ids) AND status = 'active' AND stale_flagged_at IS NULL",
            [
                'now' => $now->format('Y-m-d H:i:s'),
                'ids' => array_map(static fn (ChargingSession $s): int => (int) $s->getId(), $candidates),
            ],
            ['ids' => ArrayParameterType::INTEGER],
        );

        // Logged AFTER the update, with what really happened.
        $this->logger->warning('Charging sessions flagged as stale.', [
            'flagged' => $flagged,
            'selected' => \count($candidates),
            'threshold_hours' => $hours,
            'session_ids' => array_map(static fn (ChargingSession $s): ?int => $s->getId(), $candidates),
        ]);

        return new StaleFlagResult($candidates, (int) $flagged);
    }
}
