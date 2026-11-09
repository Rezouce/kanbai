<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261109100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'CHECK (required_approvals >= 0) on team_task_type and database default \'todo\' on task.status';
    }

    public function up(Schema $schema): void
    {
        $negative = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM team_task_type WHERE required_approvals < 0');
        $this->abortIf($negative > 0, sprintf('%d team_task_type row(s) have a negative required_approvals: fix them before adding the CHECK constraint.', $negative));

        $this->addSql('ALTER TABLE team_task_type ADD CONSTRAINT chk_team_task_type_required_approvals CHECK (required_approvals >= 0)');
        $this->addSql('ALTER TABLE task ALTER status SET DEFAULT \'todo\'');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE team_task_type DROP CONSTRAINT chk_team_task_type_required_approvals');
        $this->addSql('ALTER TABLE task ALTER status DROP DEFAULT');
    }
}
