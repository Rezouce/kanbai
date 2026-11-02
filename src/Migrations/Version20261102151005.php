<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Hand-written: Doctrine cannot map an expression index, so this one lives in the
 * migration only. DBAL's PostgreSQL introspection skips expression indexes entirely, so
 * it never shows up in schema diffs (make:migration, doctrine:schema:validate). See the
 * "Projects" section of docs/architecture.md.
 */
final class Version20261102151005 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'TASK 020: project names unique case-insensitively (unique index on LOWER(name))';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE UNIQUE INDEX uniq_project_name_lower ON project (LOWER(name))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_project_name_lower');
    }
}
