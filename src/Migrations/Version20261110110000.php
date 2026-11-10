<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261110110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'task.version: optimistic version (TASK 136), 1 for the existing rows';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE task ADD version INT DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE task DROP version');
    }
}
