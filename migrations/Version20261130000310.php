<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130000310 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Replace the stale-session index with one that also covers stale_flagged_at (applied migrations are never edited).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_charging_session_status_started_at ON charging_session');
        $this->addSql('CREATE INDEX idx_charging_session_status_stale_started_at ON charging_session (status, stale_flagged_at, started_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_charging_session_status_stale_started_at ON charging_session');
        $this->addSql('CREATE INDEX idx_charging_session_status_started_at ON charging_session (status, started_at)');
    }
}
