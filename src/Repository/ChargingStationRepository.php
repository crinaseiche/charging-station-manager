<?php

declare(strict_types=1);

namespace App\Repository;

use App\Api\StationListQuery;
use App\Entity\ChargingStation;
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

        return $builder;
    }
}
