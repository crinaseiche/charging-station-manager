<?php

declare(strict_types=1);

namespace App\Repository;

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
     * Uses the (status, started_at) index; the limit keeps one run small (the next run continues).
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
     * One page of sessions, newest first. The station is loaded in the same query (fetch join),
     * so showing the station of every row does not cost one extra query per row (N+1).
     *
     * @return list<ChargingSession>
     */
    public function search(SessionListQuery $query): array
    {
        /** @var list<ChargingSession> $sessions */
        $sessions = $this->filtered($query)
            ->join('s.station', 'st')
            ->addSelect('st')
            ->orderBy('s.startedAt', \SortDirection::Descending)
            ->addOrderBy('s.id', \SortDirection::Descending)
            ->setFirstResult($query->offset())
            ->setMaxResults($query->limit)
            ->getQuery()
            ->getResult();

        return $sessions;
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
