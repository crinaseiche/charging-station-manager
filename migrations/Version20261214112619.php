<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Task 018, increment B: meter_reading, the store of the telemetry experiment (unique reading_id = idempotent store).
 */
final class Version20261214112619 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Task 018 B: meter_reading table for the telemetry throughput experiment';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE meter_reading (id INT AUTO_INCREMENT NOT NULL, reading_id VARCHAR(36) NOT NULL, station_id INT NOT NULL, meter_wh BIGINT NOT NULL, measured_at DATETIME NOT NULL, consumer VARCHAR(16) NOT NULL, stored_at DATETIME NOT NULL, UNIQUE INDEX uniq_meter_reading_reading (reading_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE meter_reading');
    }
}
