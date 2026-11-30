<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Backfill step of the expand / backfill / contract migration of charging_session.energy_wh (docs/learning/
 * legacy-code-and-compatibility.md): fills the new column for sessions that were completed before it existed.
 *
 * - Keyset pagination: each round reads the next ids after the last one it handled (`id > :last ORDER BY id LIMIT n`,
 *   a primary-key range scan) and updates exactly those rows by id. The total work is linear in the table size;
 *   re-scanning from the start for every batch (UPDATE ... WHERE energy_wh IS NULL LIMIT n) would be quadratic and
 *   would keep locks on every row it passed.
 * - Short transactions: one small UPDATE per round, locking only the rows of that round.
 * - Idempotent and resumable: only rows with energy_wh IS NULL are touched, so running it again (or after a crash)
 *   never changes a filled row.
 * - Safe next to running code: new sessions fill the column themselves when they complete. During a rolling deploy
 *   an old instance can still complete sessions without it: run the backfill again when the last one is gone.
 */
final class EnergyBackfill
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /** Completed sessions that still have no energy_wh and can be filled (the stop meter is known). */
    public function remaining(): int
    {
        return (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM charging_session WHERE status = 'completed' AND energy_wh IS NULL AND meter_stop_wh IS NOT NULL",
        );
    }

    /**
     * Completed sessions that cannot be filled because their stop meter is missing: corrupt legacy data that a
     * person has to look at. The later CHECK constraint would reject them, so the command reports them.
     */
    public function unfillable(): int
    {
        return (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM charging_session WHERE status = 'completed' AND energy_wh IS NULL AND meter_stop_wh IS NULL",
        );
    }

    /**
     * @return int number of rows updated
     */
    public function run(int $batchSize = 1000): int
    {
        if ($batchSize < 1 || $batchSize > 10000) {
            throw new \InvalidArgumentException('The batch size must be between 1 and 10000.');
        }

        $total = 0;
        $lastId = 0;
        while (true) {
            $ids = $this->connection->fetchFirstColumn(
                "SELECT id FROM charging_session
                 WHERE id > :last AND status = 'completed' AND energy_wh IS NULL AND meter_stop_wh IS NOT NULL
                 ORDER BY id LIMIT ".$batchSize,
                ['last' => $lastId],
            );
            if ([] === $ids) {
                return $total;
            }

            $total += (int) $this->connection->executeStatement(
                'UPDATE charging_session SET energy_wh = meter_stop_wh - meter_start_wh WHERE id IN (:ids) AND energy_wh IS NULL',
                ['ids' => array_map('intval', $ids)],
                ['ids' => ArrayParameterType::INTEGER],
            );
            $lastId = (int) end($ids);
        }
    }
}
