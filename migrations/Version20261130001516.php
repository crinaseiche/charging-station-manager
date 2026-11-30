<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130001516 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'EXPAND step: nullable charging_session.energy_wh (backfilled by app:sessions:backfill-energy; readers migrate later).';
    }

    public function up(Schema $schema): void
    {
        // Nullable, no default, added last: MySQL 8 does this online (ALGORITHM=INSTANT), old code ignores the column.
        $this->addSql('ALTER TABLE charging_session ADD energy_wh INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE charging_session DROP energy_wh');
    }
}
