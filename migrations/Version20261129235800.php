<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129235800 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Flag stale sessions: nullable stale_flagged_at (expand-only change) and an index for the detector.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE charging_session ADD stale_flagged_at DATETIME DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_charging_session_status_started_at ON charging_session (status, started_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_charging_session_status_started_at ON charging_session');
        $this->addSql('ALTER TABLE charging_session DROP stale_flagged_at');
    }
}
