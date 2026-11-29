<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129231118 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the charging_session table with a RESTRICT foreign key to charging_station.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE charging_session (id INT AUTO_INCREMENT NOT NULL, status VARCHAR(20) NOT NULL, started_at DATETIME NOT NULL, ended_at DATETIME DEFAULT NULL, meter_start_wh INT NOT NULL, meter_stop_wh INT DEFAULT NULL, price_cents_per_kwh INT NOT NULL, currency VARCHAR(3) NOT NULL, cost_cents INT DEFAULT NULL, version INT DEFAULT 1 NOT NULL, station_id INT NOT NULL, INDEX idx_charging_session_station_status (station_id, status), INDEX idx_charging_session_started_at (started_at), INDEX IDX_FBAE428021BDB235 (station_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE charging_session ADD CONSTRAINT FK_FBAE428021BDB235 FOREIGN KEY (station_id) REFERENCES charging_station (id) ON DELETE RESTRICT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE charging_session DROP FOREIGN KEY FK_FBAE428021BDB235');
        $this->addSql('DROP TABLE charging_session');
    }
}
