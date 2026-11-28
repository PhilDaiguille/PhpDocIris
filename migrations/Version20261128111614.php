<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261128111614 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE file_change ADD revision_status VARCHAR(20) DEFAULT NULL');
        $this->addSql('ALTER TABLE file_change ADD en_revision VARCHAR(40) DEFAULT NULL');
        $this->addSql('ALTER TABLE file_change ADD en_head_revision VARCHAR(40) DEFAULT NULL');
        $this->addSql('ALTER TABLE file_change ADD maintainer VARCHAR(100) DEFAULT NULL');
        $this->addSql('ALTER TABLE file_change ADD lines_added INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE file_change ADD lines_removed INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE file_change ADD checked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE file_change DROP revision_status');
        $this->addSql('ALTER TABLE file_change DROP en_revision');
        $this->addSql('ALTER TABLE file_change DROP en_head_revision');
        $this->addSql('ALTER TABLE file_change DROP maintainer');
        $this->addSql('ALTER TABLE file_change DROP lines_added');
        $this->addSql('ALTER TABLE file_change DROP lines_removed');
        $this->addSql('ALTER TABLE file_change DROP checked_at');
    }
}
