<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261110100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'attachment.comment_id: ON DELETE RESTRICT instead of CASCADE (comments must be deleted through CommentDeletion, which removes the files)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE attachment DROP CONSTRAINT FK_795FD9BBF8697D13');
        $this->addSql('ALTER TABLE attachment ADD CONSTRAINT FK_795FD9BBF8697D13 FOREIGN KEY (comment_id) REFERENCES comment (id) ON DELETE RESTRICT NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE attachment DROP CONSTRAINT FK_795FD9BBF8697D13');
        $this->addSql('ALTER TABLE attachment ADD CONSTRAINT FK_795FD9BBF8697D13 FOREIGN KEY (comment_id) REFERENCES comment (id) ON DELETE CASCADE NOT DEFERRABLE');
    }
}
