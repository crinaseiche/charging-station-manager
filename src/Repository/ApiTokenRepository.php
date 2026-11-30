<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ApiToken;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ApiToken>
 */
class ApiTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ApiToken::class);
    }

    public function findOneByHash(string $tokenHash): ?ApiToken
    {
        return $this->findOneBy(['tokenHash' => $tokenHash]);
    }

    /**
     * Tokens of one user, oldest first.
     *
     * @return list<ApiToken>
     */
    public function findForUser(User $user): array
    {
        /** @var list<ApiToken> $tokens */
        $tokens = $this->findBy(['user' => $user], ['createdAt' => 'ASC', 'id' => 'ASC']);

        return $tokens;
    }

    /** Deletes every expired token with one statement (served by the expires_at index). Returns how many. */
    public function deleteExpired(\DateTimeImmutable $now): int
    {
        return (int) $this->createQueryBuilder('t')
            ->delete()
            ->where('t.expiresAt <= :now')
            ->setParameter('now', $now)
            ->getQuery()
            ->execute();
    }
}
