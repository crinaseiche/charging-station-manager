<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129233744 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create payment, invoice and the Messenger Doctrine transport table.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE invoice (id INT AUTO_INCREMENT NOT NULL, number VARCHAR(30) NOT NULL, amount_cents INT NOT NULL, currency VARCHAR(3) NOT NULL, issued_at DATETIME NOT NULL, payment_id INT NOT NULL, UNIQUE INDEX uniq_invoice_payment (payment_id), UNIQUE INDEX uniq_invoice_number (number), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE payment (id INT AUTO_INCREMENT NOT NULL, status VARCHAR(20) NOT NULL, amount_cents INT NOT NULL, currency VARCHAR(3) NOT NULL, idempotency_key VARCHAR(64) NOT NULL, attempts INT NOT NULL, provider_reference VARCHAR(100) DEFAULT NULL, failure_reason VARCHAR(255) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, session_id INT NOT NULL, UNIQUE INDEX uniq_payment_session (session_id), UNIQUE INDEX uniq_payment_idempotency_key (idempotency_key), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE messenger_messages (id BIGINT AUTO_INCREMENT NOT NULL, body LONGTEXT NOT NULL, headers LONGTEXT NOT NULL, queue_name VARCHAR(190) NOT NULL, created_at DATETIME NOT NULL, available_at DATETIME NOT NULL, delivered_at DATETIME DEFAULT NULL, INDEX IDX_75EA56E0FB7336F0E3BD61CE16BA31DBBF396750 (queue_name, available_at, delivered_at, id), PRIMARY KEY (id))');
        $this->addSql('ALTER TABLE invoice ADD CONSTRAINT FK_906517444C3A3BB FOREIGN KEY (payment_id) REFERENCES payment (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE payment ADD CONSTRAINT FK_6D28840D613FECDF FOREIGN KEY (session_id) REFERENCES charging_session (id) ON DELETE RESTRICT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE invoice DROP FOREIGN KEY FK_906517444C3A3BB');
        $this->addSql('ALTER TABLE payment DROP FOREIGN KEY FK_6D28840D613FECDF');
        $this->addSql('DROP TABLE invoice');
        $this->addSql('DROP TABLE payment');
        $this->addSql('DROP TABLE messenger_messages');
    }
}
