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
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Domain\Task\Exception\TaskLockedInActiveSprintException;
use App\Entity\Attachment;
use App\Entity\Developer;
use App\Entity\Task;
use App\Repository\CommentRepository;
use App\Repository\SprintOccurrenceRepository;
use App\Repository\TaskRepository;
use App\Service\Task\ApprovalReset;
use Doctrine\DBAL\LockMode;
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
 *
 * Concurrency (TASK 154; lock order: team row, then task row): add, delete and replace run in one
 * explicit DBAL transaction (not wrapInTransaction(), which closes the EntityManager on a business
 * exception) that locks the team row of the task, then reloads the task FOR UPDATE (approvals
 * included). The rules (archived, active sprint, locked after closing, references of the
 * attachment) are checked, and the approval reset is decided, under these locks on committed
 * data: a concurrent archiving, sprint start or approval is seen or serialized. A task deleted
 * meanwhile gives TaskNotFoundException.
 */
final class TaskAttachments
{
    public function __construct(
        private readonly AttachmentStorage $storage,
        private readonly ApprovalReset $approvalReset,
        private readonly EntityManagerInterface $entityManager,
        private readonly SprintOccurrenceRepository $occurrences,
        private readonly CommentRepository $comments,
        private readonly TaskRepository $tasks,
        private readonly OrphanRichTextAttachments $orphans,
    ) {
    }

    /**
     * Stores the file and returns the persisted (flushed) attachment.
     *
     * @throws AnonymizationNotConfirmedException when $anonymized is false
     * @throws InvalidAttachmentContextException  for the comment context
     * @throws TaskNotFoundException               the task was deleted since the caller read it
     */
    public function add(Task $task, Developer $uploadedBy, AttachmentContext $context, \SplFileInfo $file, string $originalName, bool $anonymized): Attachment
    {
        if (AttachmentContext::Comment === $context) {
            throw InvalidAttachmentContextException::forContext($context);
        }
        if (!$anonymized) {
            throw AnonymizationNotConfirmedException::create();
        }
        $stored = null;
        try {
            return $this->locked($task, function () use ($task, $uploadedBy, $context, $file, $originalName, &$stored): Attachment {
                $this->assertNotLocked($task);

                return $stored = $this->store($task, $uploadedBy, $context, $file, $originalName);
            });
        } catch (\Throwable $exception) {
            $this->discard($stored);

            throw $exception;
        }
    }

    /**
     * Removes the attachment (row, then file once flushed) and applies the approval reset rule.
     *
     * @throws CommentAttachmentNotEditableException for a comment attachment
     * @throws AttachmentStillReferencedException    referenced by the description, the DoD or a comment (TASK 114): nothing changes
     * @throws TaskNotFoundException                 the task was deleted since the caller read it
     */
    public function delete(Attachment $attachment, Developer $actor): void
    {
        $this->assertEditable($attachment);

        $this->locked($attachment->getTask(), function () use ($attachment): void {
            $task = $attachment->getTask();
            $this->assertNotLocked($task);

            $contexts = $this->referencingContexts($attachment);
            if ([] !== $contexts) {
                throw AttachmentStillReferencedException::forAttachment($attachment->getOriginalName(), $contexts);
            }

            $this->entityManager->remove($attachment);
            $this->approvalReset->afterContentChange($task);
            $this->entityManager->flush();
        });

        $this->storage->deleteFiles([$attachment]);
    }

    /**
     * TASK 197: abandons the files uploaded by the rich text editor and never saved (cancelled
     * edition). Among $ids, the attachments of THIS task in the description / dod contexts that no
     * document references (description, DoD, comments) are removed (rows, then files once
     * committed); every other id (unknown, other task, task context, still referenced) is
     * ignored. Not a content change: the approvals are never reset.
     *
     * @param list<int> $ids
     *
     * @throws ArchivedTaskException             the task is archived
     * @throws TaskLockedInActiveSprintException the task is in an active sprint
     * @throws TaskLockedAfterClosingException   the task is Done in a closed sprint
     * @throws TaskNotFoundException             the task was deleted since the caller read it
     */
    public function discardUnsaved(Task $task, Developer $actor, array $ids): void
    {
        if ([] === $ids) {
            return;
        }

        $removed = $this->locked($task, function () use ($task, $ids): array {
            $this->assertNotLocked($task);

            $orphans = $this->orphans->find($task, $ids);
            foreach ($orphans as $orphan) {
                $this->entityManager->remove($orphan);
            }
            $this->entityManager->flush();

            return $orphans;
        });

        $this->storage->deleteFiles($removed);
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
     * @throws TaskNotFoundException                 the task was deleted since the caller read it
     */
    public function replace(Attachment $attachment, Developer $actor, \SplFileInfo $file, string $originalName, bool $anonymized): Attachment
    {
        $this->assertEditable($attachment);
        if (!$anonymized) {
            throw AnonymizationNotConfirmedException::create();
        }

        $replacement = null;
        try {
            $this->locked($attachment->getTask(), function () use ($attachment, $actor, $file, $originalName, &$replacement): void {
                $task = $attachment->getTask();
                $this->assertNotLocked($task);

                $replacement = $this->store($task, $actor, $attachment->getContext(), $file, $originalName);
                $this->entityManager->flush();
                $this->rewriteReferences($task, (int) $attachment->getId(), (int) $replacement->getId());
                $this->entityManager->remove($attachment);
                $this->approvalReset->afterContentChange($task);
                $this->entityManager->flush();
            });
        } catch (\Throwable $exception) {
            $this->discard($replacement);

            throw $exception;
        }

        $this->storage->deleteFiles([$attachment]);

        return $replacement;
    }

    /**
     * Runs $work in one DBAL transaction, the team row of the task locked, then the task row
     * reloaded FOR UPDATE; commits after $work (which flushes). Rolls back on any exception.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     *
     * @throws TaskNotFoundException the task row does not exist anymore
     */
    private function locked(Task $task, \Closure $work): mixed
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $this->entityManager->lock($task->getTeam(), LockMode::PESSIMISTIC_WRITE);
            $this->tasks->lockById($task->getId());

            $result = $work();
            $connection->commit();

            return $result;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $exception;
        }
    }

    /**
     * After a rollback: removes the file written for the change and forgets the new row.
     */
    private function discard(?Attachment $attachment): void
    {
        if (null === $attachment) {
            return;
        }
        $this->storage->deleteFiles([$attachment]);
        if ($this->entityManager->contains($attachment)) {
            $this->entityManager->detach($attachment);
        }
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
