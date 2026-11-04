<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261104134407 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Comment of the story points modifications at the sprint closing: comment.sprint_occurrence_id, drop sprint_occurrence.closing_comment';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE comment ADD sprint_occurrence_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE comment ADD CONSTRAINT FK_9474526C12C0D2F7 FOREIGN KEY (sprint_occurrence_id) REFERENCES sprint_occurrence (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_9474526C12C0D2F7 ON comment (sprint_occurrence_id)');
        $this->addSql('ALTER TABLE sprint_occurrence DROP closing_comment');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE comment DROP CONSTRAINT FK_9474526C12C0D2F7');
        $this->addSql('DROP INDEX UNIQ_9474526C12C0D2F7');
        $this->addSql('ALTER TABLE comment DROP sprint_occurrence_id');
        $this->addSql('DROP INDEX IDX_65FB8B9AC128A630');
        $this->addSql('ALTER TABLE sprint_occurrence ADD closing_comment TEXT DEFAULT NULL');
    }
}
