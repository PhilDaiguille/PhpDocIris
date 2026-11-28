<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261128110613 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE lock_keys (key_id VARCHAR(64) NOT NULL, key_token VARCHAR(44) NOT NULL, key_expiration INT NOT NULL, PRIMARY KEY (key_id))');
        $this->addSql('ALTER TABLE project ADD issue_label VARCHAR(100) DEFAULT NULL');
        // Existing projects (php/doc-es) use the bot's "sync-en" label.
        $this->addSql("UPDATE project SET issue_label = 'sync-en'");
        $this->addSql('ALTER TABLE synchronization_issue ADD source_pull_request_url VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE synchronization_issue ADD linked_pull_requests JSON NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE lock_keys');
        $this->addSql('ALTER TABLE project DROP issue_label');
        $this->addSql('ALTER TABLE synchronization_issue DROP source_pull_request_url');
        $this->addSql('ALTER TABLE synchronization_issue DROP linked_pull_requests');
    }
}
