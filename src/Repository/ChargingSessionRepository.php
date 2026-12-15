<?php

declare(strict_types=1);

namespace App\Repository;

use App\Api\ActiveSessionSummary;
use App\Api\SessionListQuery;
use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Enum\SessionStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ChargingSession>
 */
class ChargingSessionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ChargingSession::class);
    }

    /** Served by the (station_id, status) index. */
    public function findActiveForStation(ChargingStation $station): ?ChargingSession
    {
        return $this->findOneBy(['station' => $station, 'status' => SessionStatus::Active]);
    }

    /**
     * Active sessions that started before the given moment and are not flagged yet, oldest first.
     * Served by the (status, stale_flagged_at, started_at) index (idx_charging_session_status_stale_started_at): the two
     * equality conditions come first, then the range and sort column, so no sort step is needed and the limit stops the
     * scan early; the limit keeps one run small (the next run continues).
     *
     * @return list<ChargingSession>
     */
    public function findStaleCandidates(\DateTimeImmutable $startedBefore, int $limit): array
    {
        /** @var list<ChargingSession> $sessions */
        $sessions = $this->createQueryBuilder('s')
            ->join('s.station', 'st')
            ->addSelect('st') // the station is shown by the command: load it with the sessions (no N+1)
            ->where('s.status = :active')
            ->andWhere('s.startedAt < :startedBefore')
            ->andWhere('s.staleFlaggedAt IS NULL')
            ->setParameter('active', SessionStatus::Active)
            ->setParameter('startedBefore', $startedBefore)
            ->orderBy('s.startedAt', \SortDirection::Ascending)
            ->addOrderBy('s.id', \SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $sessions;
    }

    /**
     * The running session of each given station, in ONE query (no N+1): station id => summary.
     * Scalar hydration: the query selects three columns and Doctrine returns plain arrays, no ChargingSession entity
     * is built. EXPLAIN: an index range scan on (station_id, status), one (station_id = ? AND status = 'active') range per id.
     *
     * @param list<int> $stationIds
     *
     * @return array<int, ActiveSessionSummary>
     */
    public function activeForStations(array $stationIds): array
    {
        if ([] === $stationIds) {
            return [];
        }

        /** @var list<array{stationId: int|string, id: int, startedAt: \DateTimeImmutable}> $rows */
        $rows = $this->createQueryBuilder('s')
            ->select('IDENTITY(s.station) AS stationId', 's.id', 's.startedAt')
            ->where('s.station IN (:stations)')
            ->andWhere('s.status = :active')
            ->setParameter('stations', $stationIds)
            ->setParameter('active', SessionStatus::Active)
            ->getQuery()
            ->getArrayResult();

        $summaries = [];
        foreach ($rows as $row) {
            $summaries[(int) $row['stationId']] = new ActiveSessionSummary($row['id'], $row['startedAt']);
        }

        return $summaries;
    }

    /**
     * Active sessions with their station (one query, the station is fetched with a join: no N+1), newest first.
     * For the live overview (Task 022). Served by the status index; the limit keeps the page bounded.
     *
     * @return list<ChargingSession>
     */
    public function activeWithStations(int $limit = 200): array
    {
        /* @var list<ChargingSession> */
        return $this->createQueryBuilder('s')
            ->addSelect('station')
            ->join('s.station', 'station')
            ->where('s.status = :active')
            ->setParameter('active', SessionStatus::Active)
            ->orderBy('s.startedAt', 'DESC')
            ->addOrderBy('s.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Which of the given stations have at least one session, active or completed, in ONE query (no N+1).
     * Index-only: EXPLAIN shows a covering "skip scan for deduplication" on the station_id index, no table row is read.
     *
     * @param list<int> $stationIds
     *
     * @return list<int>
     */
    public function stationIdsWithSessions(array $stationIds): array
    {
        if ([] === $stationIds) {
            return [];
        }

        /** @var list<array{stationId: int|string}> $rows */
        $rows = $this->createQueryBuilder('s')
            ->select('DISTINCT IDENTITY(s.station) AS stationId')
            ->where('s.station IN (:stations)')
            ->setParameter('stations', $stationIds)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): int => (int) $row['stationId'], $rows);
    }

    public function existsForStation(ChargingStation $station): bool
    {
        return [] !== $this->createQueryBuilder('s')
            ->select('s.id')
            ->where('s.station = :station')
            ->setParameter('station', $station)
            ->setMaxResults(1)
            ->getQuery()
            ->getScalarResult();
    }

    /**
     * One page of sessions, newest first (the id breaks ties). The second step loads the sessions together with their
     * station (fetch join), so showing the station of every row does not cost one extra query per row (N+1).
     *
     * Two steps on purpose ("ids first"): step 1 asks only for the ids of the page, which MySQL answers from the
     * covering index on started_at (or the stale index) without touching the table; step 2 loads those few rows by
     * primary key. A single query with the join made MySQL abandon the index from about the 25th page on and sort
     * all rows (measured on 100,000 sessions: 0.8 ms for page 10, 60 to 240 ms from page 25; the review filter read
     * almost the whole index to find 20 flagged rows). One more constant query, no index, same result and order.
     *
     * @return list<ChargingSession>
     */
    public function search(SessionListQuery $query): array
    {
        /** @var list<int|string> $found */
        $found = $this->filtered($query)
            ->select('s.id')
            ->orderBy('s.startedAt', \SortDirection::Descending)
            ->addOrderBy('s.id', \SortDirection::Descending)
            ->setFirstResult($query->offset())
            ->setMaxResults($query->limit)
            ->getQuery()
            ->getSingleColumnResult();
        $ids = array_map('intval', $found);
        if ([] === $ids) {
            return [];
        }

        /** @var list<ChargingSession> $sessions */
        $sessions = $this->createQueryBuilder('s')
            ->join('s.station', 'st')
            ->addSelect('st')
            ->where('s.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        // IN (...) does not keep the order of step 1: hand the sessions out in the order of the ids. A session that was
        // deleted between the two steps is simply not there.
        $byId = [];
        foreach ($sessions as $session) {
            $byId[(int) $session->getId()] = $session;
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }

        return $ordered;
    }

    public function countMatching(SessionListQuery $query): int
    {
        return (int) $this->filtered($query)
            ->select('COUNT(s.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function filtered(SessionListQuery $query): QueryBuilder
    {
        $builder = $this->createQueryBuilder('s');

        if (null !== $query->stationId) {
            $builder->andWhere('IDENTITY(s.station) = :stationId')->setParameter('stationId', $query->stationId);
        }
        if (null !== $query->status) {
            $builder->andWhere('s.status = :status')->setParameter('status', $query->status);
        }
        if (true === $query->stale) {
            $builder->andWhere('s.staleFlaggedAt IS NOT NULL');
        } elseif (false === $query->stale) {
            $builder->andWhere('s.staleFlaggedAt IS NULL');
        }

        return $builder;
    }
}
