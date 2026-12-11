<?php

declare(strict_types=1);

namespace App\Report;

use App\Api\SessionReportQuery;
use App\Enum\PaymentStatus;
use App\Enum\ReportGroupBy;
use App\Enum\SessionStatus;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Read model for charging activity: two aggregate queries (the rows and the totals), computed in the database.
 *
 * Why DBAL and not entities: a report is a set of numbers, not objects. Loading thousands of sessions and
 * summing them in PHP would be slow and memory hungry; one `JOIN ... GROUP BY` returns only the result rows.
 * No N+1: the station name comes from the same query (JOIN), the payment from a LEFT JOIN.
 *
 * Performance notes (measured plans: docs/learning/mysql-performance.md):
 * - one covering index (status, ended_at, currency, station_id, cost_cents, meter_*, energy_wh) answers the whole scan;
 *   every column read here must be in it, or MySQL switches to the stale-session index (Task 017: 5-8x slower);
 * - the payment join uses the unique index on payment.session_id;
 * - the result is bounded by LIMIT.
 */
final class SessionReportService
{
    /** Longest period a report may cover (days). */
    public const MAX_DAYS = 366;

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
        #[Autowire('%app.tariff.currency%')]
        private readonly string $currency,
        /** Rows returned at most (stations or days); the totals still cover everything. */
        #[Autowire('%app.report.max_rows%')]
        private readonly int $maxRows = 500,
    ) {
    }

    /**
     * Resolves the defaults (last 30 days, ending today, UTC), checks the period and builds the report.
     *
     * @throws ValidationFailedException
     */
    public function reportFor(SessionReportQuery $query): SessionReport
    {
        [$from, $to] = $this->period($query);

        return $this->report($from, $to, $query->groupBy);
    }

    /**
     * Resolves the period: defaults (the 30 days ending today, UTC), strict YYYY-MM-DD parsing, and the limits.
     * An empty string counts as "not given". Used by the API, the web page and the explain command, so all of them
     * accept and reject exactly the same input.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     *
     * @throws ValidationFailedException
     */
    public function period(SessionReportQuery $query): array
    {
        $utc = new \DateTimeZone('UTC');
        $to = $this->parseDay('to', $query->to) ?? $this->clock->now()->setTimezone($utc)->setTime(0, 0);
        $from = $this->parseDay('from', $query->from) ?? $to->modify('-29 days');

        if ($from > $to) {
            $this->reject('from', 'The first day must not be after the last day.', $query->from);
        }
        if ($from->diff($to)->days >= self::MAX_DAYS) {
            $this->reject('from', sprintf('A report covers at most %d days.', self::MAX_DAYS), $query->from);
        }

        return [$from, $to];
    }

    /** Exactly "YYYY-MM-DD" (a real calendar day); anything else, such as "+1 year" or "2026-02-30", is rejected. */
    private function parseDay(string $field, ?string $value): ?\DateTimeImmutable
    {
        if (null === $value || '' === $value) {
            return null;
        }

        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        if (false === $day || $day->format('Y-m-d') !== $value) {
            $this->reject($field, 'This value is not a valid date (use YYYY-MM-DD).', $value);
        }

        return $day;
    }

    /**
     * @param \DateTimeImmutable $from first day (included), time ignored
     * @param \DateTimeImmutable $to   last day (included), time ignored
     */
    public function report(\DateTimeImmutable $from, \DateTimeImmutable $to, ReportGroupBy $groupBy): SessionReport
    {
        // One read-only transaction = one consistent snapshot (REPEATABLE READ): a session that completes while the
        // report runs cannot be in the totals but not in the rows.
        [$fetched, $totals] = $this->connection->transactional(function () use ($from, $to, $groupBy): array {
            return [
                $this->buildQuery($from, $to, $groupBy)->executeQuery()->fetchAllAssociative(),
                $this->buildTotalsQuery($from, $to)->executeQuery()->fetchAssociative(),
            ];
        });
        \assert(\is_array($totals));

        // One row more than the cap was requested: that is how "exactly the cap" is told apart from "cut".
        $truncated = \count($fetched) > $this->maxRows;
        $rows = [];
        foreach (\array_slice($fetched, 0, $this->maxRows) as $row) {
            $rows[] = new SessionReportRow(
                (string) $row['group_key'],
                (string) $row['group_label'],
                (int) $row['sessions'],
                (int) $row['energy_wh'],
                (int) $row['billed_cents'],
                (int) $row['paid_cents'],
            );
        }

        return new SessionReport(
            $from->format('Y-m-d'),
            $to->format('Y-m-d'),
            $groupBy,
            $this->currency,
            new SessionReportRow('total', 'Total', (int) $totals['sessions'], (int) $totals['energy_wh'], (int) $totals['billed_cents'], (int) $totals['paid_cents']),
            $rows,
            $truncated,
        );
    }

    /**
     * The SQL of the totals query (no grouping, no row cap) for EXPLAIN. Same builder as report().
     *
     * @return array{sql: string, params: array<int<0, max>|string, mixed>}
     */
    public function describeTotalsQuery(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $builder = $this->buildTotalsQuery($from, $to);

        return ['sql' => $builder->getSQL(), 'params' => $builder->getParameters()];
    }

    /**
     * The SQL as text with its parameters, for EXPLAIN (app:report:explain). Same builder as report().
     *
     * @return array{sql: string, params: array<int<0, max>|string, mixed>}
     */
    public function describeQuery(\DateTimeImmutable $from, \DateTimeImmutable $to, ReportGroupBy $groupBy): array
    {
        $builder = $this->buildQuery($from, $to, $groupBy);

        return ['sql' => $builder->getSQL(), 'params' => $builder->getParameters()];
    }

    private function buildQuery(\DateTimeImmutable $from, \DateTimeImmutable $to, ReportGroupBy $groupBy): QueryBuilder
    {
        $builder = $this->filteredBuilder($from, $to)->setMaxResults($this->maxRows + 1);

        if (ReportGroupBy::Station === $groupBy) {
            $builder
                ->addSelect('st.id AS group_key', 'st.name AS group_label')
                ->join('s', 'charging_station', 'st', 'st.id = s.station_id')
                ->groupBy('st.id', 'st.name')
                ->orderBy('paid_cents', 'DESC')
                ->addOrderBy('st.id', 'ASC');
        } else {
            $builder
                ->addSelect('DATE(s.ended_at) AS group_key', 'DATE(s.ended_at) AS group_label')
                ->groupBy('DATE(s.ended_at)')
                ->orderBy('group_key', 'ASC');
        }

        return $builder;
    }

    /** Same filter and sums as the rows, without grouping and without a row cap: the real totals of the period. */
    private function buildTotalsQuery(\DateTimeImmutable $from, \DateTimeImmutable $to): QueryBuilder
    {
        return $this->filteredBuilder($from, $to);
    }

    /** The shared part: which sessions count, and what is summed. */
    private function filteredBuilder(\DateTimeImmutable $from, \DateTimeImmutable $to): QueryBuilder
    {
        return $this->connection->createQueryBuilder()
            ->select(
                'COUNT(s.id) AS sessions',
                // Stored energy first; the meters only for rows the backfill has not reached yet (same rule as
                // ChargingSession::getEnergyWh(), expand / backfill / contract in ADR-0014).
                'COALESCE(SUM(COALESCE(s.energy_wh, s.meter_stop_wh - s.meter_start_wh)), 0) AS energy_wh',
                'COALESCE(SUM(s.cost_cents), 0) AS billed_cents',
                'COALESCE(SUM(CASE WHEN p.status = :succeeded THEN p.amount_cents ELSE 0 END), 0) AS paid_cents',
            )
            ->from('charging_session', 's')
            ->leftJoin('s', 'payment', 'p', 'p.session_id = s.id')
            ->where('s.status = :completed')
            ->andWhere('s.ended_at >= :from')
            ->andWhere('s.ended_at < :toExclusive')
            // One currency only (the tariff currency): amounts in different currencies must never be added up.
            ->andWhere('s.currency = :currency')
            ->setParameter('succeeded', PaymentStatus::Succeeded->value)
            ->setParameter('completed', SessionStatus::Completed->value)
            ->setParameter('from', $from->setTime(0, 0)->format('Y-m-d H:i:s'))
            ->setParameter('toExclusive', $to->setTime(0, 0)->modify('+1 day')->format('Y-m-d H:i:s'))
            ->setParameter('currency', $this->currency);
    }

    private function reject(string $field, string $message, mixed $value): never
    {
        throw new ValidationFailedException($value, new ConstraintViolationList([new ConstraintViolation($message, null, [], $value, $field, $value)]));
    }
}
