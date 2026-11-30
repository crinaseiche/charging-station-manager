<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130000536 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Covering index for the session reports (measured: docs/learning/mysql-performance.md).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX idx_charging_session_report ON charging_session (status, ended_at, currency, station_id, cost_cents, meter_start_wh, meter_stop_wh)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_charging_session_report ON charging_session');
    }
}
