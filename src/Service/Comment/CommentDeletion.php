<?php

namespace App\Service\Comment;

use App\Entity\Comment;
use App\Repository\AttachmentRepository;
use App\Service\Attachment\AttachmentStorage;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes a comment for good, with its attachments (rows and files):
 * single entry point for every comment deletion.
 *
 * Files are removed only after the database flush succeeded, so a failed
 * deletion never leaves rows pointing to missing files.
 */
final class CommentDeletion
{
    public function __construct(
        private readonly AttachmentRepository $attachments,
        private readonly AttachmentStorage $storage,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function delete(Comment $comment): void
    {
        $attachments = $this->attachments->findByComment($comment);

        foreach ($attachments as $attachment) {
            $this->entityManager->remove($attachment);
        }
        $this->entityManager->remove($comment);
        $this->entityManager->flush();

        $this->storage->deleteFiles($attachments);
    }
}
