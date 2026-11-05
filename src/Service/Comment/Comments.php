<?php

namespace App\Service\Comment;

use App\Domain\Attachment\AttachmentContext;
use App\Domain\Attachment\AttachmentName;
use App\Domain\Attachment\Exception\AnonymizationNotConfirmedException;
use App\Domain\Comment\Exception\ClosingCommentImmutableException;
use App\Domain\Comment\Exception\EmptyCommentException;
use App\Domain\Comment\Exception\NotCommentAuthorException;
use App\Domain\RichText\Exception\InvalidRichTextException;
use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Task;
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
    ) {
    }

    /**
     * @param array<mixed> $content TipTap JSON document
     *
     * @throws InvalidRichTextException
     * @throws EmptyCommentException
     */
    public function add(Task $task, Developer $author, array $content): Comment
    {
        $this->checkContent($content, $task, null);

        $comment = new Comment($task, $author, $content);
        $this->entityManager->persist($comment);
        $this->entityManager->flush();

        return $comment;
    }

    /**
     * Adds the comment and its files (attachments of the comment, in order, uploaded by the author)
     * in one transaction, without any anonymization confirmation (MCP, TASK 067). Nothing is kept
     * when a step fails, stored files included.
     *
     * @param array<mixed>                               $content TipTap JSON document
     * @param list<array{name: string, content: string}> $files   original name and raw bytes
     *
     * @throws InvalidRichTextException
     * @throws EmptyCommentException
     */
    public function addWithFiles(Task $task, Developer $author, array $content, array $files): Comment
    {
        $this->checkContent($content, $task, null);

        /** @var list<Attachment> $stored */
        $stored = [];
        try {
            return $this->entityManager->wrapInTransaction(function () use ($task, $author, $content, $files, &$stored): Comment {
                $comment = new Comment($task, $author, $content);
                $this->entityManager->persist($comment);
                $this->entityManager->flush();

                foreach ($files as $file) {
                    $stored[] = $this->storage->storeForComment($comment, $author, AttachmentName::normalize($file['name']), $file['content']);
                }

                return $comment;
            });
        } catch (\Throwable $exception) {
            // Rolled back: no row references the stored files any more.
            $this->storage->deleteFiles($stored);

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
        if ('text' === $type && \is_string($node['text'] ?? null) && 1 === preg_match('/[^\s\p{Z}]/u', $node['text'])) {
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
