<?php

namespace App\Service\Attachment;

use App\Domain\Attachment\AttachmentContext;
use App\Domain\Attachment\AttachmentName;
use App\Domain\Attachment\Exception\AnonymizationNotConfirmedException;
use App\Domain\Attachment\Exception\CommentAttachmentNotEditableException;
use App\Domain\Attachment\Exception\InvalidAttachmentContextException;
use App\Domain\Attachment\Exception\AttachmentStillReferencedException;
use App\Domain\RichText\FileReferences;
use App\Domain\Task\ClosedTaskLockRule;
use App\Domain\Task\Exception\ArchivedTaskException;
use App\Domain\Task\Exception\TaskLockedAfterClosingException;
use App\Domain\Task\Exception\TaskLockedInActiveSprintException;
use App\Entity\Attachment;
use App\Entity\Developer;
use App\Entity\Task;
use App\Repository\CommentRepository;
use App\Repository\SprintOccurrenceRepository;
use App\Service\Task\ApprovalReset;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Attachments of a task outside comments (contexts task, description, dod): add, delete,
 * replace. Any format, stored byte for byte (no automatic anonymization).
 *
 * - The anonymization confirmation ($anonymized) is required for every new file (add and
 *   replace): it is the UI/HTTP rule of TASK 029. Use cases that do not go through the UI
 *   (MCP) do not apply it and should not call these methods with a fake confirmation.
 * - An archived task is read only (TASK 118): add, delete and replace throw ArchivedTaskException.
 * - Comment attachments change with their comment (TASK 030): refused here.
 * - Adding never touches the approvals; deleting and replacing call
 *   ApprovalReset::afterContentChange() (reset iff Ready for work and in the backlog).
 * - Files: a file written for a change that fails is removed; replaced/deleted files are
 *   removed only after the database change was committed.
 */
final class TaskAttachments
{
    public function __construct(
        private readonly AttachmentStorage $storage,
        private readonly ApprovalReset $approvalReset,
        private readonly EntityManagerInterface $entityManager,
        private readonly SprintOccurrenceRepository $occurrences,
        private readonly CommentRepository $comments,
    ) {
    }

    /**
     * Stores the file and returns the persisted (flushed) attachment.
     *
     * @throws AnonymizationNotConfirmedException when $anonymized is false
     * @throws InvalidAttachmentContextException  for the comment context
     */
    public function add(Task $task, Developer $uploadedBy, AttachmentContext $context, \SplFileInfo $file, string $originalName, bool $anonymized): Attachment
    {
        if (AttachmentContext::Comment === $context) {
            throw InvalidAttachmentContextException::forContext($context);
        }
        if (!$anonymized) {
            throw AnonymizationNotConfirmedException::create();
        }
        $this->assertNotLocked($task);

        return $this->store($task, $uploadedBy, $context, $file, $originalName);
    }

    /**
     * Removes the attachment (row, then file once flushed) and applies the approval reset rule.
     *
     * @throws CommentAttachmentNotEditableException for a comment attachment
     * @throws AttachmentStillReferencedException    referenced by the description, the DoD or a comment (TASK 114): nothing changes
     */
    public function delete(Attachment $attachment, Developer $actor): void
    {
        $this->assertEditable($attachment);
        $this->assertNotLocked($attachment->getTask());

        $contexts = $this->referencingContexts($attachment);
        if ([] !== $contexts) {
            throw AttachmentStillReferencedException::forAttachment($attachment->getOriginalName(), $contexts);
        }

        $this->entityManager->remove($attachment);
        $this->approvalReset->afterContentChange($attachment->getTask());
        $this->entityManager->flush();

        $this->storage->deleteFiles([$attachment]);
    }

    /**
     * @return list<string> "description" | "dod" | "comment" (distinct, in this order)
     */
    private function referencingContexts(Attachment $attachment): array
    {
        $id = $attachment->getId();
        if (null === $id) {
            return [];
        }
        $task = $attachment->getTask();
        $contexts = [];
        if (FileReferences::referencesAttachment($task->getDescription(), $id)) {
            $contexts[] = 'description';
        }
        if (FileReferences::referencesAttachment($task->getDod(), $id)) {
            $contexts[] = 'dod';
        }
        foreach ($this->comments->findByTask($task) as $comment) {
            if (FileReferences::referencesAttachment($comment->getContent(), $id)) {
                $contexts[] = 'comment';
                break;
            }
        }

        return $contexts;
    }

    /**
     * Rewrites the references to $oldId (description, DoD, comments of the task) to $newId.
     */
    private function rewriteReferences(Task $task, int $oldId, int $newId): void
    {
        $description = $task->getDescription();
        $dod = $task->getDod();
        $task->rewriteFileReferences(
            null === $description ? null : FileReferences::replaceAttachmentId($description, $oldId, $newId),
            null === $dod ? null : FileReferences::replaceAttachmentId($dod, $oldId, $newId),
        );
        foreach ($this->comments->findByTask($task) as $comment) {
            $comment->rewriteFileReferences(FileReferences::replaceAttachmentId($comment->getContent(), $oldId, $newId));
        }
    }

    /**
     * Replaces the attachment by a new one (new id, same task and context, uploaded by
     * $actor); the old row and file are removed, then the approval reset rule applies.
     * All-or-nothing: on failure the old attachment is kept and the new file removed.
     *
     * @throws CommentAttachmentNotEditableException for a comment attachment
     * @throws AnonymizationNotConfirmedException    when $anonymized is false
     */
    public function replace(Attachment $attachment, Developer $actor, \SplFileInfo $file, string $originalName, bool $anonymized): Attachment
    {
        $this->assertEditable($attachment);
        if (!$anonymized) {
            throw AnonymizationNotConfirmedException::create();
        }
        $this->assertNotLocked($attachment->getTask());

        $replacement = null;
        try {
            $this->entityManager->wrapInTransaction(function () use ($attachment, $actor, $file, $originalName, &$replacement): void {
                $task = $attachment->getTask();
                $replacement = $this->store($task, $actor, $attachment->getContext(), $file, $originalName);
                $this->entityManager->flush();
                $this->rewriteReferences($task, (int) $attachment->getId(), (int) $replacement->getId());
                $this->entityManager->remove($attachment);
                $this->approvalReset->afterContentChange($task);
                $this->entityManager->flush();
            });
        } catch (\Throwable $exception) {
            // Rolled back: no row references the new file any more.
            if ($replacement instanceof Attachment) {
                $this->storage->deleteFiles([$replacement]);
            }

            throw $exception;
        }

        $this->storage->deleteFiles([$attachment]);

        return $replacement;
    }

    /**
     * @throws ArchivedTaskException             the task is archived (TASK 118)
     * @throws TaskLockedInActiveSprintException the task is in an active sprint
     * @throws TaskLockedAfterClosingException   the task is Done in a closed sprint (TASK 117)
     */
    private function assertNotLocked(Task $task): void
    {
        if ($task->isArchived()) {
            throw ArchivedTaskException::forReadOnly($task->getTitle());
        }
        $inActiveSprint = $this->occurrences->isInActiveSprint($task);
        if ($inActiveSprint) {
            throw TaskLockedInActiveSprintException::forTask($task->getTitle());
        }
        ClosedTaskLockRule::assertNotLocked($task, $inActiveSprint, $this->occurrences->hasTakenPartInAClosedSprint($task));
    }

    private function assertEditable(Attachment $attachment): void
    {
        if (AttachmentContext::Comment === $attachment->getContext()) {
            throw CommentAttachmentNotEditableException::forAttachment($attachment->getId());
        }
    }

    private function store(Task $task, Developer $uploadedBy, AttachmentContext $context, \SplFileInfo $file, string $originalName): Attachment
    {
        $name = AttachmentName::normalize($originalName);

        return match ($context) {
            AttachmentContext::Task => $this->storage->storeForTask($task, $uploadedBy, $name, $file),
            AttachmentContext::Description => $this->storage->storeForDescription($task, $uploadedBy, $name, $file),
            AttachmentContext::Dod => $this->storage->storeForDod($task, $uploadedBy, $name, $file),
            AttachmentContext::Comment => throw InvalidAttachmentContextException::forContext($context),
        };
    }
}
