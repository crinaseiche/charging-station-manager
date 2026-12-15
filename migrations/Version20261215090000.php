<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Task 022 (ADR-0019): meter readings are stored only in DynamoDB. The MySQL table of the Task 019 throughput
 * experiment held synthetic benchmark readings only and no code uses it any more. down() recreates it empty.
 */
final class Version20261215090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Task 022: drop meter_reading (telemetry lives in DynamoDB only)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE meter_reading');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE TABLE meter_reading (id INT AUTO_INCREMENT NOT NULL, reading_id VARCHAR(36) NOT NULL, station_id INT NOT NULL, meter_wh BIGINT NOT NULL, measured_at DATETIME NOT NULL, consumer VARCHAR(16) NOT NULL, stored_at DATETIME NOT NULL, UNIQUE INDEX uniq_meter_reading_reading (reading_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
    }
}
