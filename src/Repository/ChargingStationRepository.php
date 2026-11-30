<?php

declare(strict_types=1);

namespace App\Repository;

use App\Api\StationListQuery;
use App\Entity\ChargingStation;
use App\Enum\SessionStatus;
use App\Enum\StationOccupancy;
use App\Enum\StationStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ChargingStation>
 */
class ChargingStationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ChargingStation::class);
    }

    /**
     * One page of stations matching the filters, in the requested order (the id breaks ties).
     *
     * @return list<ChargingStation>
     */
    public function search(StationListQuery $query): array
    {
        /** @var list<ChargingStation> $stations */
        $stations = $this->filtered($query)
            ->orderBy('s.'.$query->sortField(), 'DESC' === $query->sortDirection() ? \SortDirection::Descending : \SortDirection::Ascending)
            ->addOrderBy('s.id', \SortDirection::Ascending)
            ->setFirstResult($query->offset())
            ->setMaxResults($query->limit)
            ->getQuery()
            ->getResult();

        return $stations;
    }

    /** Number of stations matching the filters, ignoring pagination. */
    public function countMatching(StationListQuery $query): int
    {
        return (int) $this->filtered($query)
            ->select('COUNT(s.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * All stations, optionally narrowed to one occupancy, ordered by name (the web list is not paginated).
     *
     * @return list<ChargingStation>
     */
    public function findForList(?StationOccupancy $occupancy): array
    {
        /** @var list<ChargingStation> $stations */
        $stations = $this->applyOccupancy($this->createQueryBuilder('s'), $occupancy)
            ->orderBy('s.name', \SortDirection::Ascending)
            ->addOrderBy('s.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $stations;
    }

    /**
     * Occupancy is not a column, so the filter asks the sessions table with a correlated EXISTS subquery.
     * EXISTS (not a JOIN): it only needs "is there a row?", so it cannot multiply the station rows. MySQL turns it
     * into a semi-join (anti-join for NOT EXISTS) that reads only the active sessions through a covering index with
     * status first (EXPLAIN: idx_charging_session_report), or per station through (station_id, status) when it
     * evaluates the subquery per row. Either way the work follows the active sessions, not the history.
     */
    private function applyOccupancy(QueryBuilder $builder, ?StationOccupancy $occupancy): QueryBuilder
    {
        if (null === $occupancy) {
            return $builder;
        }

        $hasActiveSession = 'EXISTS (SELECT 1 FROM App\Entity\ChargingSession occ WHERE occ.station = s AND occ.status = :occupancySessionStatus)';
        $builder->setParameter('occupancySessionStatus', SessionStatus::Active);

        return match ($occupancy) {
            StationOccupancy::Charging => $builder->andWhere($hasActiveSession),
            StationOccupancy::Available => $builder
                ->andWhere('s.status = :occupancyStationStatus')
                ->andWhere('NOT '.$hasActiveSession)
                ->setParameter('occupancyStationStatus', StationStatus::Active),
            StationOccupancy::Unavailable => $builder
                ->andWhere('s.status <> :occupancyStationStatus')
                ->andWhere('NOT '.$hasActiveSession)
                ->setParameter('occupancyStationStatus', StationStatus::Active),
        };
    }

    private function filtered(StationListQuery $query): QueryBuilder
    {
        $builder = $this->createQueryBuilder('s');

        if (null !== $query->status) {
            $builder->andWhere('s.status = :status')->setParameter('status', $query->status);
        }

        if (null !== $query->q && '' !== $query->q) {
            // Escape the LIKE wildcards so that "%" and "_" in the search text match literally
            // (backslash is MySQL's default escape character).
            $builder
                ->andWhere('s.name LIKE :q OR s.address LIKE :q OR s.serialNumber LIKE :q')
                ->setParameter('q', '%'.addcslashes($query->q, '%_\\').'%');
        }

        return $this->applyOccupancy($builder, $query->occupancy);
    }
}
