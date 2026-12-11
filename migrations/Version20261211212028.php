<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Task 017: the report now reads energy_wh, so the covering report index must contain it (measured: without it MySQL
 * picks the stale-session index and the report is 5-8x slower, docs/features/017-report-reads-energy-wh.md).
 *
 * MySQL cannot change the columns of an existing index. Dropping and adding it in ONE ALTER TABLE keeps the table
 * without the index for no moment in between. ALGORITHM=INPLACE, LOCK=NONE makes "online" a requirement instead of
 * an assumption: InnoDB builds the index while reads and writes continue, and if MySQL ever could not do that it
 * refuses the statement (ER_ALTER_OPERATION_NOT_SUPPORTED) instead of silently copying the table or blocking writes.
 * It still takes a short exclusive metadata lock at the start and the end, so it waits behind long transactions.
 */
final class Version20261211212028 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Report index also covers energy_wh (Task 017, measured).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE charging_session DROP INDEX idx_charging_session_report, ADD INDEX idx_charging_session_report (status, ended_at, currency, station_id, cost_cents, meter_start_wh, meter_stop_wh, energy_wh), ALGORITHM=INPLACE, LOCK=NONE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE charging_session DROP INDEX idx_charging_session_report, ADD INDEX idx_charging_session_report (status, ended_at, currency, station_id, cost_cents, meter_start_wh, meter_stop_wh), ALGORITHM=INPLACE, LOCK=NONE');
    }
}
