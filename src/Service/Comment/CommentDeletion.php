<?php

namespace App\Service\Comment;

use App\Entity\Comment;
use App\Repository\AttachmentRepository;
use App\Service\Attachment\AttachmentStorage;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes a comment for good, with its attachments (rows and files):
 * single entry point for every comment deletion.
 *
 * The comment row is locked first (like Comments::addAttachment()), so an attachment added
 * concurrently is either listed here or refused, never left as an orphan file.
 * Files are removed only after the database commit succeeded, so a failed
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
        $attachments = $this->entityManager->wrapInTransaction(function () use ($comment): array {
            $this->entityManager->lock($comment, LockMode::PESSIMISTIC_WRITE);
            $attachments = $this->attachments->findByComment($comment);

            foreach ($attachments as $attachment) {
                $this->entityManager->remove($attachment);
            }
            $this->entityManager->remove($comment);
            $this->entityManager->flush();

            return $attachments;
        });

        $this->storage->deleteFiles($attachments);
    }
}
