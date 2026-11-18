<?php

namespace App\Service\Comment;

use App\Domain\Attachment\AttachmentContext;
use App\Domain\Attachment\AttachmentName;
use App\Domain\Attachment\Exception\AnonymizationNotConfirmedException;
use App\Domain\Comment\Exception\ClosingCommentImmutableException;
use App\Domain\Comment\Exception\EmptyCommentException;
use App\Domain\Comment\Exception\NotCommentAuthorException;
use App\Domain\RichText\Exception\InvalidRichTextException;
use App\Domain\RichText\FileReferences;
use App\Domain\RichText\PlainTextDocument;
use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Task;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Repository\TaskRepository;
use App\Service\Attachment\AttachmentStorage;
use App\Service\RichText\RichTextValidator;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Comments of a task (TASK 030): add, edit, delete, add attachments.
 *
 * - Any developer may comment any task at any time: blocked, in an active sprint, archived.
 * - Only the author may edit or delete a comment, or add attachments to it
 *   (NotCommentAuthorException).
 * - A sprint closing comment (TASK 053) belongs to the immutable history of the sprint: nobody may
 *   edit or delete it, or add attachments to it (ClosingCommentImmutableException, TASK 054).
 * - The content is a rich text document checked by RichTextValidator (context comment): an
 *   image/attachment node may only reference an attachment of that very comment, so a new
 *   comment references none; attachments are added to the comment afterwards, then the
 *   content is edited to reference them. A comment cannot be empty (EmptyCommentException).
 * - Attachments no longer referenced by the content are kept (listed with the comment);
 *   they are deleted with the comment only (CommentDeletion).
 * - Comments never change the approvals of the task (no ApprovalReset).
 * - Refusals change nothing: every check runs before any write.
 */
final class Comments
{
    public function __construct(
        private readonly RichTextValidator $richText,
        private readonly AttachmentStorage $storage,
        private readonly CommentDeletion $deletion,
        private readonly EntityManagerInterface $entityManager,
        private readonly TaskRepository $tasks,
    ) {
    }

    /**
     * @param array<mixed> $content TipTap JSON document
     *
     * @throws InvalidRichTextException
     * @throws EmptyCommentException
     * @throws TaskNotFoundException    the task was deleted meanwhile (checked under the task row lock)
     */
    public function add(Task $task, Developer $author, array $content): Comment
    {
        $this->checkContent($content, $task, null);

        $comment = null;
        $connection = $this->entityManager->getConnection();
        // Explicit DBAL transaction rather than wrapInTransaction(), which closes the EntityManager on any exception.
        $connection->beginTransaction();
        try {
            $this->tasks->lockById($task->getId());

            $comment = new Comment($task, $author, $content);
            $this->entityManager->persist($comment);
            $this->entityManager->flush();
            $connection->commit();

            return $comment;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            if (null !== $comment && $this->entityManager->contains($comment)) {
                $this->entityManager->detach($comment);
            }

            throw $exception;
        }
    }

    /**
     * Adds the comment and its files (attachments of the comment, in order, uploaded by the author)
     * in one transaction, without any anonymization confirmation (MCP, TASK 067). The "image" /
     * "attachment" nodes of the content may reference a file by its index ("fileIndex", TASK 105):
     * once the files are stored, the references are rewritten as "attachmentId" and the final
     * content is checked like in the interface. Nothing is kept when a step fails, stored files
     * included.
     *
     * Concurrency (TASK 154; lock order: team row, then task row): the transaction locks the team
     * row of the task, then reloads the task FOR UPDATE, so the comment is never written on a task
     * deleted or, with $refuseArchived, archived since the caller read it.
     *
     * @param array<mixed>                               $content        TipTap JSON document
     * @param list<array{name: string, content: string}> $files          original name and raw bytes
     * @param bool                                       $refuseArchived an archived task is refused (TaskNotFoundException), checked under the lock
     * @param \Closure(): void|null                      $guard          called under the locks, before any write; may throw to refuse (TASK 200: author still active)
     *
     * @throws InvalidRichTextException
     * @throws EmptyCommentException
     * @throws TaskNotFoundException    the task was deleted (or archived, with $refuseArchived) meanwhile
     */
    public function addWithFiles(Task $task, Developer $author, array $content, array $files, bool $refuseArchived = false, ?\Closure $guard = null): Comment
    {
        $referenced = FileReferences::collect($content, 'comment', \count($files));
        if ([] === $referenced) {
            $this->checkContent($content, $task, null);
        }

        /** @var list<Attachment> $stored */
        $stored = [];
        $comment = null;
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->lock($task->getTeam(), LockMode::PESSIMISTIC_WRITE);
            $this->tasks->lockById($task->getId());
            if ($refuseArchived && $task->isArchived()) {
                throw TaskNotFoundException::forId($task->getId());
            }
            if (null !== $guard) {
                $guard();
            }

            $comment = new Comment($task, $author, $content);
            $this->entityManager->persist($comment);
            $this->entityManager->flush();

            $attachmentIds = [];
            foreach ($files as $index => $file) {
                $attachment = $this->storage->storeForComment($comment, $author, AttachmentName::normalize($file['name']), $file['content']);
                $stored[] = $attachment;
                $attachmentIds[$index] = (int) $attachment->getId();
            }

            if ([] !== $referenced) {
                $comment->rewriteFileReferences(FileReferences::rewrite($content, $attachmentIds));
                $this->checkContent($comment->getContent(), $task, $comment);
                $this->entityManager->flush();
            }

            $connection->commit();

            return $comment;
        } catch (\Throwable $exception) {
            // Rolled back: no row references the stored files any more.
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->storage->deleteFiles($stored);
            foreach ([...$stored, $comment] as $entity) {
                if (null !== $entity && $this->entityManager->contains($entity)) {
                    $this->entityManager->detach($entity);
                }
            }

            throw $exception;
        }
    }

    /**
     * @param array<mixed> $content TipTap JSON document
     *
     * @throws NotCommentAuthorException
     * @throws InvalidRichTextException
     * @throws EmptyCommentException
     */
    public function edit(Comment $comment, Developer $developer, array $content): void
    {
        $this->assertAuthor($comment, $developer);
        $this->checkContent($content, $comment->getTask(), $comment);

        $comment->editContent($content);
        $this->entityManager->flush();
    }

    /**
     * Deletes the comment for good with its attachments (rows and files).
     *
     * @throws NotCommentAuthorException
     */
    public function delete(Comment $comment, Developer $developer): void
    {
        $this->assertAuthor($comment, $developer);

        $this->deletion->delete($comment);
    }

    /**
     * Stores the file as an attachment of the comment (context comment), uploaded by the
     * author; returns it persisted. The anonymization confirmation is the UI/HTTP rule of
     * TASK 029 (see TaskAttachments).
     *
     * @throws NotCommentAuthorException
     * @throws AnonymizationNotConfirmedException when $anonymized is false
     */
    public function addAttachment(Comment $comment, Developer $developer, \SplFileInfo $file, string $originalName, bool $anonymized): Attachment
    {
        $this->assertAuthor($comment, $developer);
        if (!$anonymized) {
            throw AnonymizationNotConfirmedException::create();
        }

        $attachment = null;
        try {
            // Locked like in CommentDeletion: a concurrent deletion either sees this attachment
            // or makes it fail (foreign key), never leaves an orphan file.
            $this->entityManager->wrapInTransaction(function () use ($comment, $developer, $file, $originalName, &$attachment): void {
                $this->entityManager->lock($comment, LockMode::PESSIMISTIC_WRITE);
                $attachment = $this->storage->storeForComment($comment, $developer, AttachmentName::normalize($originalName), $file);
            });
        } catch (\Throwable $exception) {
            // Rolled back: no row references the stored file any more.
            if ($attachment instanceof Attachment) {
                $this->storage->deleteFiles([$attachment]);
            }

            throw $exception;
        }

        return $attachment;
    }

    /**
     * @throws ClosingCommentImmutableException
     * @throws NotCommentAuthorException
     */
    private function assertAuthor(Comment $comment, Developer $developer): void
    {
        if ($comment->isClosingComment()) {
            throw ClosingCommentImmutableException::forComment($comment->getId());
        }

        $authorId = $comment->getAuthor()->getId();
        if (null === $authorId || $authorId !== $developer->getId()) {
            throw NotCommentAuthorException::forComment($comment->getId());
        }
    }

    /**
     * @param array<mixed> $content
     *
     * @throws InvalidRichTextException
     * @throws EmptyCommentException
     */
    private function checkContent(array $content, Task $task, ?Comment $comment): void
    {
        $this->richText->validate($content, $task, AttachmentContext::Comment, $comment);
        if (!self::hasContent($content)) {
            throw EmptyCommentException::create();
        }
    }

    /**
     * Whether the (valid) document holds a non-whitespace text or an image/attachment node.
     *
     * @param array<mixed> $node
     */
    private static function hasContent(array $node): bool
    {
        $type = $node['type'] ?? null;
        if ('image' === $type || 'attachment' === $type) {
            return true;
        }
        if ('text' === $type && \is_string($node['text'] ?? null) && !PlainTextDocument::isBlank($node['text'])) {
            return true;
        }

        foreach (\is_array($node['content'] ?? null) ? $node['content'] : [] as $child) {
            if (\is_array($child) && self::hasContent($child)) {
                return true;
            }
        }

        return false;
    }
}
