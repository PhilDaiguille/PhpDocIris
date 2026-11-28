<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261128174214 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Glossary entry kind: term (sent to the model) or forbidden wording (flagged on proposals)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP INDEX uniq_40dc8026166d1f9ce70a1dca50fe78d');
        $this->addSql('ALTER TABLE glossary_entry ADD kind VARCHAR(20) DEFAULT \'term\' NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_40DC8026166D1F9CE70A1DC3BC4BCD9A50FE78D ON glossary_entry (project_id, target_language, kind, term)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP INDEX UNIQ_40DC8026166D1F9CE70A1DC3BC4BCD9A50FE78D');
        $this->addSql('ALTER TABLE glossary_entry DROP kind');
        $this->addSql('CREATE UNIQUE INDEX uniq_40dc8026166d1f9ce70a1dca50fe78d ON glossary_entry (project_id, target_language, term)');
    }
}
