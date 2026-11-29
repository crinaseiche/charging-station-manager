<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\ORM\EntityManagerInterface;

/**
 * Runs a callback in a database transaction.
 *
 * EntityManager::wrapInTransaction() CLOSES the entity manager when the callback throws, which is
 * wrong for expected business errors (a conflict is not a crash), so this helper only rolls back.
 */
final class Transactions
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function run(callable $callback): mixed
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $result = $callback();
            $this->entityManager->flush();
            $connection->commit();

            return $result;
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }
    }
}
