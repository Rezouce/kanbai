<?php

namespace App\Service\Task;

use App\Domain\Attachment\AttachmentContext;
use App\Domain\RichText\Exception\InvalidRichTextException;
use App\Domain\Task\Exception\ArchivedTaskException;
use App\Domain\Task\Exception\InvalidStoryPointsException;
use App\Domain\Task\Exception\InvalidTaskProjectException;
use App\Domain\Task\Exception\InvalidTaskTitleException;
use App\Domain\Task\Exception\InvalidTaskTypeException;
use App\Domain\Task\ClosedTaskLockRule;
use App\Domain\Task\Exception\TaskLockedAfterClosingException;
use App\Domain\Task\Exception\TaskLockedInActiveSprintException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Domain\Task\Exception\TaskVersionConflictException;
use App\Domain\Task\StoryPoints;
use App\Domain\Task\TaskTitle;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Repository\ProjectRepository;
use App\Repository\SprintOccurrenceRepository;
use App\Repository\TaskRepository;
use App\Repository\TaskTypeRepository;
use App\Repository\TeamTaskTypeRepository;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Attachment\OrphanRichTextAttachments;
use App\Service\RichText\RichTextValidator;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Task editing use case (API and, later, MCP): title, description and DoD (TASK 027), story
 * points (TASK 028: App\Domain\Task\StoryPoints rules; the mandatory rule of the team is not
 * checked here, only when the task enters a sprint), project and type (TASK 031).
 *
 * Partial (see TaskEditCommand) and atomic: everything is validated first, then applied and
 * flushed, so a refusal changes neither the entity nor the database. Any developer may edit
 * any task, except archived ones (ArchivedTaskException on an actual change, TASK 106); $actor is the author of the change (history, later).
 * Rich text documents are validated by RichTextValidator (images / attachments of the same
 * task, in the description resp. DoD context) and stored exactly as given.
 *
 * Only ACTUAL changes count: a title equal after trim, an equal JSON document (object key
 * order ignored), equal story points (5 and 5.0 alike), null for an already empty field, the
 * current project / type id are no change. Then (TASK 031):
 * - a task in an active sprint is locked: any actual change throws
 *   TaskLockedInActiveSprintException, nothing changed (a command without actual change is a
 *   no-op, even then);
 * - an actual change of the title, description, DoD or story points calls
 *   ApprovalReset::afterContentChange() once (reset iff the task WAS Ready for work, in the
 *   backlog). TASK 115 evaluation order: readiness is computed first, before any setter and
 *   before the type reassignment, then the changes are applied, then the reset is decided with
 *   that earlier readiness; so title + type resets iff the task was ready with its former type;
 * - a project or type change alone keeps the approvals; readiness follows the new (team, type)
 *   association on the fly (ReadyForWork, nothing stored).
 *
 * Concurrency (lock order of TaskCreation / TeamTaskTypeAssociation: team row, then type
 * rows): when there is an actual change, one explicit transaction locks the team row of the
 * task (FOR UPDATE), so the active sprint check and the association check of a new type are
 * serialized with the use cases taking that lock (dissociation, sprint use cases); the new type
 * row is then share-locked (FOR SHARE, reloading deletedAt), serializing with TaskTypeDeletion
 * / TaskTypeGlobalDeletion. A new project is share-locked too (like at creation) and checked
 * (exists, active) on its locked state, serializing with ProjectManagement::delete() / archive().
 * The task row is locked through TaskRepository::lockById() (TaskNotFoundException when deleted
 * meanwhile); the description and DoD are validated a second time under that lock (TASK 196),
 * so an attachment deleted in between is refused (InvalidRichTextException) and nothing changes.
 *
 * TASK 197: an edit carrying the description and/or the DoD also deletes, in the same transaction, the
 * attachments of the description / dod contexts referenced by no document anymore (OrphanRichTextAttachments;
 * their files once committed). Not a content change: the approvals are not reset for it.
 */
final class TaskEditing
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RichTextValidator $richText,
        private readonly ApprovalReset $approvalReset,
        private readonly ReadyForWork $readyForWork,
        private readonly SprintOccurrenceRepository $occurrences,
        private readonly ProjectRepository $projects,
        private readonly TaskTypeRepository $taskTypes,
        private readonly TeamTaskTypeRepository $associations,
        private readonly TaskRepository $tasks,
        private readonly OrphanRichTextAttachments $orphans,
        private readonly AttachmentStorage $storage,
    ) {
    }

    /**
     * @throws InvalidTaskTitleException         blank (after trim) or longer than 255 characters
     * @throws InvalidRichTextException          invalid description or DoD
     * @throws InvalidStoryPointsException       negative or not finite story points
     * @throws InvalidTaskProjectException       unknown or archived project
     * @throws InvalidTaskTypeException          unknown or deleted type, or type not associated with the task's team
     * @throws TaskLockedInActiveSprintException actual change of a task in an active sprint
     * @throws TaskLockedAfterClosingException  actual change of a Done task of a closed sprint (TASK 117)
     * @throws ArchivedTaskException             actual change of an archived task (archiving is definitive)
     * @throws TaskVersionConflictException      actual change with an expected version (TASK 136) that is no longer the stored one
     * @throws TaskNotFoundException             the task was deleted since the caller read it (checked under the lock)
     */
    public function edit(Task $task, Developer $actor, TaskEditCommand $command): void
    {
        $title = null === $command->title ? null : TaskTitle::normalize($command->title);
        if ($command->descriptionProvided) {
            $this->richText->validate($command->description, $task, AttachmentContext::Description);
        }
        if ($command->dodProvided) {
            $this->richText->validate($command->dod, $task, AttachmentContext::Dod);
        }
        if ($command->storyPointsProvided) {
            StoryPoints::assertValid($command->storyPoints);
        }

        $titleChanged = null !== $title && $title !== $task->getTitle();
        $descriptionChanged = $command->descriptionProvided && !self::sameDocument($command->description, $task->getDescription());
        $dodChanged = $command->dodProvided && !self::sameDocument($command->dod, $task->getDod());
        $storyPointsChanged = $command->storyPointsProvided && $command->storyPoints !== $task->getStoryPoints();
        $projectChanged = null !== $command->projectId && $command->projectId !== $task->getProject()->getId();
        $typeChanged = null !== $command->typeId && $command->typeId !== $task->getType()->getId();
        $contentChanged = $titleChanged || $descriptionChanged || $dodChanged || $storyPointsChanged;

        if ($projectChanged) {
            // Early refusal (error precedence); checked again on the locked state below.
            $this->activeProject((int) $command->projectId);
        }

        if (!$contentChanged && !$projectChanged && !$typeChanged) {
            return;
        }

        $connection = $this->entityManager->getConnection();
        // Explicit DBAL transaction rather than wrapInTransaction(), which closes the
        // EntityManager on any exception, refusals included.
        $connection->beginTransaction();
        $orphans = [];

        try {
            $this->entityManager->lock($task->getTeam(), LockMode::PESSIMISTIC_WRITE);
            // Archived check under the team lock, on fresh state: a concurrent archiving is seen.
            // Through the repository: a task deleted while waiting for the lock is reported (TaskNotFoundException).
            $this->tasks->lockById($task->getId());
            if ($task->isArchived()) {
                throw ArchivedTaskException::forEdit($task->getTitle());
            }
            // TASK 196: the rich text references (attachments) are validated again under the lock,
            // an attachment deleted since the first validation is refused (nothing is changed).
            if ($command->descriptionProvided) {
                $this->richText->validate($command->description, $task, AttachmentContext::Description);
            }
            if ($command->dodProvided) {
                $this->richText->validate($command->dod, $task, AttachmentContext::Dod);
            }
            // TASK 136: optimistic check on the fresh version, under the lock, before any change.
            if (null !== $command->expectedVersion && $command->expectedVersion !== $task->getVersion()) {
                throw TaskVersionConflictException::forTask($task->getTitle(), $command->expectedVersion, $task->getVersion());
            }
            $type = $typeChanged ? $this->lockUsableType((int) $command->typeId, $task) : null;
            // Share-locked (serializes with ProjectManagement::delete() / archive()) and checked on its locked state.
            $project = $projectChanged ? $this->lockActiveProject((int) $command->projectId) : null;

            $inActiveSprint = $this->occurrences->isInActiveSprint($task);
            if ($inActiveSprint) {
                throw TaskLockedInActiveSprintException::forTask($task->getTitle());
            }
            ClosedTaskLockRule::assertNotLocked($task, $inActiveSprint, $this->occurrences->hasTakenPartInAClosedSprint($task));

            // TASK 115: readiness is evaluated BEFORE any modification (setters, project, type), on
            // the refreshed task; the reset decision below uses this value, whatever the new type.
            $wasReady = $contentChanged && $this->readyForWork->isReady($task);

            if ($titleChanged) {
                $task->setTitle((string) $title);
            }
            if ($descriptionChanged) {
                $task->setDescription($command->description);
            }
            if ($dodChanged) {
                $task->setDod($command->dod);
            }
            if ($storyPointsChanged) {
                $task->setStoryPoints($command->storyPoints);
            }
            if (null !== $project) {
                $task->moveToProject($project);
            }
            if (null !== $type) {
                $task->reassignType($type);
            }
            if ($contentChanged) {
                $this->approvalReset->afterContentChange($task, $wasReady);
            }

            // TASK 197: saving the description / DoD drops the files of these contexts that no
            // document references any more (rows here, files after the commit); never an approval reset.
            $orphans = $command->descriptionProvided || $command->dodProvided ? $this->orphans->find($task) : [];
            foreach ($orphans as $orphan) {
                $this->entityManager->remove($orphan);
            }

            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }

        $this->storage->deleteFiles($orphans);
    }

    private function activeProject(int $projectId): Project
    {
        $project = $this->projects->find($projectId);
        if (null === $project) {
            throw InvalidTaskProjectException::notFound($projectId);
        }
        if ($project->isArchived()) {
            throw InvalidTaskProjectException::archived($project->getName());
        }

        return $project;
    }

    /** Must be called inside the transaction: FOR SHARE on the project row, existence and archiving read on the locked state. */
    private function lockActiveProject(int $projectId): Project
    {
        $project = $this->projects->lockById($projectId);
        if (null === $project) {
            throw InvalidTaskProjectException::notFound($projectId);
        }
        if ($project->isArchived()) {
            throw InvalidTaskProjectException::archived($project->getName());
        }

        return $project;
    }

    /** Must be called with the team row locked: the association cannot vanish afterwards. */
    private function lockUsableType(int $typeId, Task $task): TaskType
    {
        $type = $this->taskTypes->find($typeId);
        if (null === $type) {
            throw InvalidTaskTypeException::notFound($typeId);
        }

        $this->entityManager->refresh($type, LockMode::PESSIMISTIC_READ);
        if ($type->isDeleted()) {
            throw InvalidTaskTypeException::deleted($type->getName());
        }
        $team = $task->getTeam();
        if (!$this->associations->isAssociated($team, $type)) {
            throw InvalidTaskTypeException::notAssociated($type->getName(), $team->getName());
        }

        return $type;
    }

    /**
     * JSON equality of two TipTap documents: object key order is ignored (a JSON object is
     * unordered), list order and scalar types are not.
     *
     * @param array<mixed>|null $a
     * @param array<mixed>|null $b
     */
    private static function sameDocument(?array $a, ?array $b): bool
    {
        if (null === $a || null === $b) {
            return $a === $b;
        }

        return self::canonical($a) === self::canonical($b);
    }

    private static function canonical(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }
        $value = array_map(self::canonical(...), $value);
        if (!array_is_list($value)) {
            ksort($value, \SORT_STRING);
        }

        return $value;
    }
}
