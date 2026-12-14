<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Task 018 (RabbitMQ event consumers): three new tables, nothing existing changes.
 * - processed_event: the consumers' inbox, primary key (consumer, event_id) detects a repeated delivery.
 * - station_daily_energy: the analytics projection (read model), one row per station, day and currency.
 * - notification_log: receipts sent by the simulated notification consumer, one per event.
 * The outbox needs no table: it is the existing messenger_messages table with queue_name 'outbox'.
 */
final class Version20261214105217 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Inbox, analytics projection and notification log for the RabbitMQ consumers (Task 018).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE notification_log (id INT AUTO_INCREMENT NOT NULL, event_id VARCHAR(36) NOT NULL, session_id INT NOT NULL, station_serial VARCHAR(100) NOT NULL, message VARCHAR(255) NOT NULL, sent_at DATETIME NOT NULL, UNIQUE INDEX uniq_notification_log_event (event_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE processed_event (consumer VARCHAR(64) NOT NULL, event_id VARCHAR(36) NOT NULL, processed_at DATETIME NOT NULL, PRIMARY KEY (consumer, event_id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE station_daily_energy (id INT AUTO_INCREMENT NOT NULL, station_id INT NOT NULL, day DATE NOT NULL, currency VARCHAR(3) NOT NULL, sessions INT NOT NULL, energy_wh BIGINT NOT NULL, revenue_cents BIGINT NOT NULL, UNIQUE INDEX uniq_station_daily_energy (station_id, day, currency), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE notification_log');
        $this->addSql('DROP TABLE processed_event');
        $this->addSql('DROP TABLE station_daily_energy');
    }
}
