<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128185111 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Strip the "./" revcheck prefix from stored file paths (the Git Data API rejects it)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE file_change SET path = substr(path, 3) WHERE path LIKE './%'");
        $this->addSql("UPDATE synchronization_issue SET title = replace(title, ' ./', ' ') WHERE title LIKE '% ./%'");
    }

    public function down(Schema $schema): void
    {
        // the prefix was never meaningful: nothing to restore
    }
}
