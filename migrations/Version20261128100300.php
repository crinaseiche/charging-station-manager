<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128100300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the charging_station table.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE charging_station (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(150) NOT NULL, serial_number VARCHAR(100) NOT NULL, address VARCHAR(255) NOT NULL, max_power_kw DOUBLE PRECISION NOT NULL, status VARCHAR(20) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE INDEX uniq_charging_station_serial_number (serial_number), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE charging_station');
    }
}
