<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ChargingSession;
use App\Entity\Payment;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Payment>
 */
class PaymentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Payment::class);
    }

    public function findForSession(ChargingSession $session): ?Payment
    {
        return $this->findOneBy(['session' => $session]);
    }
}
