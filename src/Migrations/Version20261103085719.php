<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261103085719 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'TASK 034: task archive comment and author (archive_comment, archived_by_id)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE task ADD archive_comment TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE task ADD archived_by_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE task ADD CONSTRAINT FK_527EDB2577BE2925 FOREIGN KEY (archived_by_id) REFERENCES developer (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_527EDB2577BE2925 ON task (archived_by_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE task DROP CONSTRAINT FK_527EDB2577BE2925');
        $this->addSql('DROP INDEX IDX_527EDB2577BE2925');
        $this->addSql('ALTER TABLE task DROP archive_comment');
        $this->addSql('ALTER TABLE task DROP archived_by_id');
    }
}
