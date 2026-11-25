<?php

namespace App\Service\Task;

use App\Domain\Attachment\AttachmentContext;
use App\Domain\Attachment\AttachmentName;
use App\Domain\RichText\Exception\InvalidRichTextException;
use App\Domain\RichText\FileReferences;
use App\Domain\Task\Exception\InvalidStoryPointsException;
use App\Domain\Task\Exception\InvalidTaskProjectException;
use App\Domain\Task\Exception\InvalidTaskTeamException;
use App\Domain\Task\Exception\InvalidTaskTitleException;
use App\Domain\Task\Exception\InvalidTaskTypeException;
use App\Domain\Task\StoryPoints;
use App\Domain\Task\TaskTitle;
use App\Entity\Attachment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Repository\ProjectRepository;
use App\Repository\TaskRepository;
use App\Repository\TaskTypeRepository;
use App\Repository\TeamRepository;
use App\Repository\TeamTaskTypeRepository;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Project\ProjectNameLock;
use App\Service\RichText\RichTextValidator;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Task creation use case (API and, later, MCP): the single entry point creating tasks.
 *
 * - Title trimmed, 1..255 characters; status To do; creator = the actor; no assignees;
 *   description / DoD (TipTap JSON, null = empty) validated by RichTextValidator (no image /
 *   attachment node: a new task has no attachment yet) and stored as given; story points
 *   (App\Domain\Task\StoryPoints: null or finite >= 0) as given; whether they are mandatory is
 *   checked only when the task enters a sprint.
 * - Project: exactly one of an existing active project id, or a project name (trimmed): the
 *   project with that name (case-insensitive, same comparison as the unique index) is reused
 *   when active, refused when archived, otherwise created in the same transaction as the
 *   task. That path runs under the ProjectNameLock lock of the name (the one ProjectManagement
 *   takes), held until the commit, so name uniqueness holds against concurrent project
 *   creations/renames and concurrent task creations with the same new name.
 * - Team: existing and active. Type: existing, not soft-deleted and associated with the team.
 * - Backlog position: the backlog is ordered by position ASC; the new task goes on top,
 *   (minimum position of the team's non-archived tasks) - 1, or 0 when there is none.
 *
 * Concurrency (lock order shared with TeamTaskTypeAssociation / TaskTypeGlobalDeletion: team
 * row first, then type rows): one explicit transaction locks the team row (FOR UPDATE,
 * through TeamRepository::lockByIds() then refresh(), reloading `archived`; a team deleted
 * meanwhile gives InvalidTaskTeamException::notFound), so the archived check, the association
 * check and the position computation cannot race with an archiving, a dissociation or another
 * creation in the team (two creations never get the same position); then the type row is share-locked
 * (FOR SHARE, reloading `deletedAt`), serializing with TaskTypeDeletion /
 * TaskTypeGlobalDeletion. The existing project is share-locked last (ProjectRepository::lockById(),
 * FOR SHARE) and its existence and `archived` flag checked on the locked state, serializing with
 * ProjectManagement::delete() / archive() (FOR UPDATE): a project deleted or archived meanwhile
 * gives InvalidTaskProjectException (422), never a foreign key failure. Pending (unflushed) changes of the team and type entities are
 * discarded by the refreshes. Every refusal rolls back: nothing (task nor project) is created.
 *
 * Inline files (command files, MCP, TASK 105): the "image" / "attachment" nodes of the description
 * and the DoD reference a file by its index ("fileIndex"). In the transaction of the task, a file
 * referenced by the description is stored with the context description, one referenced by the DoD
 * with the context dod, any other as a direct attachment of the task (context task); the references
 * are then rewritten as "attachmentId" and the final documents are validated like in the interface.
 * A file referenced by both documents is stored twice, once per context (two attachments, like the same
 * file inserted in both editors of the interface): each document is rewritten with the id of its own
 * attachment, so an attachment keeps a single context. A refusal leaves no stored file either.
 */
final class TaskCreation
{
    public const int TITLE_MAX_LENGTH = TaskTitle::MAX_LENGTH;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
        private readonly ProjectNameLock $projectNameLock,
        private readonly ProjectRepository $projects,
        private readonly TeamRepository $teams,
        private readonly TaskTypeRepository $taskTypes,
        private readonly TeamTaskTypeRepository $associations,
        private readonly TaskRepository $tasks,
        private readonly RichTextValidator $richText,
        private readonly AttachmentStorage $storage,
    ) {
    }

    /**
     * Creates, flushes and returns the task.
     *
     * @param \Closure(Team): void|null $teamGuard called under the team lock, on the reloaded team (members included),
     *                                             before the archived check; it refuses by throwing (the creation is rolled back)
     *
     * @throws InvalidTaskTitleException   blank (after trim) or longer than 255 characters
     * @throws InvalidTaskProjectException none or both of projectId / projectName, blank or invalid projectName, unknown or archived project
     * @throws InvalidTaskTeamException    unknown or archived team
     * @throws InvalidTaskTypeException    unknown or soft-deleted type, or type not associated with the team
     * @throws InvalidStoryPointsException negative or not finite story points
     * @throws InvalidRichTextException    invalid description or DoD (a new task has no attachment: any image / attachment node is refused)
     */
    public function create(Developer $creator, TaskCreationCommand $command, ?\Closure $teamGuard = null): Task
    {
        return $this->createWithOutcome($creator, $command, $teamGuard)->task;
    }

    /**
     * Same as create() (same exceptions), also telling whether this very call created the project
     * (TASK 197: new project name; false when an existing project was given or reused).
     *
     * @param \Closure(Team): void|null $teamGuard see create()
     */
    public function createWithOutcome(Developer $creator, TaskCreationCommand $command, ?\Closure $teamGuard = null): TaskCreationResult
    {
        $title = $this->checkTitle($command->title);
        StoryPoints::assertValid($command->storyPoints);
        $projectName = $this->checkProjectChoice($command);
        $references = $this->checkFileReferences($command);

        /** @var list<object> $persisted entities written by the attempt, forgotten when it fails */
        $persisted = [];
        try {
            if (null === $projectName) {
                $task = $this->inTransaction(function () use (&$persisted, $creator, $command, $title, $references, $teamGuard): Task {
                    return $this->doCreate(
                        $creator,
                        $command,
                        $title,
                        fn (): Project => $this->activeProjectById((int) $command->projectId),
                        $references,
                        $persisted,
                        $teamGuard,
                    );
                });

                return new TaskCreationResult($task, false);
            }

            $task = $this->projectNameLock->run($projectName, function () use (&$persisted, $creator, $command, $title, $references, $projectName, $teamGuard): Task {
                return $this->inTransaction(function () use (&$persisted, $creator, $command, $title, $references, $projectName, $teamGuard): Task {
                    return $this->doCreate(
                        $creator,
                        $command,
                        $title,
                        fn (): Project => $this->activeProjectByName($projectName),
                        $references,
                        $persisted,
                        $teamGuard,
                    );
                });
            });

            return new TaskCreationResult($task, [] !== array_filter($persisted, static fn (object $entity): bool => $entity instanceof Project));
        } catch (\Throwable $exception) {
            // Rolled back: no row references the stored files any more.
            $this->storage->deleteFiles(array_filter($persisted, static fn (object $entity): bool => $entity instanceof Attachment));
            if ($this->entityManager->isOpen()) {
                foreach ($persisted as $entity) {
                    if ($this->entityManager->contains($entity)) {
                        $this->entityManager->detach($entity);
                    }
                }
            }

            throw $exception;
        }
    }

    /**
     * @return array{description: list<int>, dod: list<int>}|null the file indexes referenced by each document, null without files
     *
     * @throws InvalidRichTextException a reference out of range
     */
    private function checkFileReferences(TaskCreationCommand $command): ?array
    {
        if ([] === $command->files) {
            return null;
        }

        $fileCount = \count($command->files);

        return [
            'description' => null === $command->description ? [] : FileReferences::collect($command->description, 'description', $fileCount),
            'dod' => null === $command->dod ? [] : FileReferences::collect($command->dod, 'DoD', $fileCount),
        ];
    }

    /**
     * @param \Closure(): Project                           $resolveProject called after the team and type checks
     * @param array{description: list<int>, dod: list<int>}|null $references indexes of the files referenced by each document
     * @param list<object>                                  $persisted      filled with the entities written
     */
    private function doCreate(Developer $creator, TaskCreationCommand $command, string $title, \Closure $resolveProject, ?array $references, array &$persisted, ?\Closure $teamGuard = null): Task
    {
        $team = $this->lockActiveTeam($command->teamId, $teamGuard);
        $type = $this->lockUsableType($command->typeId, $team);
        $project = $resolveProject();

        $minimum = $this->tasks->findMinBacklogPosition($team);

        $task = new Task($title, $project, $team, $type, $creator);
        $task->setDescription($command->description);
        $task->setDod($command->dod);
        $task->setStoryPoints($command->storyPoints);
        $task->setBacklogPosition(null === $minimum ? 0 : $minimum - 1);

        if (null === $references) {
            // Same rules as editing; the task is not persisted yet, so no attachment can be referenced.
            $this->richText->validate($task->getDescription(), $task, AttachmentContext::Description);
            $this->richText->validate($task->getDod(), $task, AttachmentContext::Dod);
        }

        if (null === $project->getId()) {
            $this->entityManager->persist($project);
            $persisted[] = $project;
        }
        $this->entityManager->persist($task);
        $persisted[] = $task;

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $exception) {
            // Only the LOWER(name) index of a new project can be violated, by a writer that
            // bypassed the name lock. The EntityManager is closed by then.
            throw InvalidTaskProjectException::nameTaken($project->getName(), $exception);
        }

        if (null !== $references) {
            $this->attachFiles($task, $creator, $command->files, $references, $persisted);
        }

        return $task;
    }

    /**
     * Stores the files of the persisted task, rewrites the references of the description and the
     * DoD, then validates the final documents like the interface does.
     *
     * A file referenced by both documents is stored once per context (two attachments, two stored
     * files): each document gets the id of the attachment of its own context. A file referenced
     * nowhere is a direct attachment of the task.
     *
     * @param list<array{name: string, content: string}>    $files
     * @param array{description: list<int>, dod: list<int>} $references
     * @param list<object>                                  $persisted
     */
    private function attachFiles(Task $task, Developer $creator, array $files, array $references, array &$persisted): void
    {
        /** @var array<int, int> $descriptionIds attachment id by file index, for the description */
        $descriptionIds = [];
        /** @var array<int, int> $dodIds attachment id by file index, for the DoD */
        $dodIds = [];
        foreach ($files as $index => $file) {
            $name = AttachmentName::normalize($file['name']);
            $inDescription = \in_array($index, $references['description'], true);
            $inDod = \in_array($index, $references['dod'], true);
            if ($inDescription) {
                $attachment = $this->storage->storeForDescription($task, $creator, $name, $file['content']);
                $persisted[] = $attachment;
                $descriptionIds[$index] = (int) $attachment->getId();
            }
            if ($inDod) {
                $attachment = $this->storage->storeForDod($task, $creator, $name, $file['content']);
                $persisted[] = $attachment;
                $dodIds[$index] = (int) $attachment->getId();
            }
            if (!$inDescription && !$inDod) {
                $persisted[] = $this->storage->storeForTask($task, $creator, $name, $file['content']);
            }
        }

        $description = $task->getDescription();
        $dod = $task->getDod();
        $task->rewriteFileReferences(
            null === $description ? null : FileReferences::rewrite($description, $descriptionIds),
            null === $dod ? null : FileReferences::rewrite($dod, $dodIds),
        );

        $this->richText->validate($task->getDescription(), $task, AttachmentContext::Description);
        $this->richText->validate($task->getDod(), $task, AttachmentContext::Dod);
        $this->entityManager->flush();
    }

    private function checkTitle(string $title): string
    {
        return TaskTitle::normalize($title);
    }

    /**
     * @return string|null the trimmed project name, null when the project is given by id
     */
    private function checkProjectChoice(TaskCreationCommand $command): ?string
    {
        if ((null === $command->projectId) === (null === $command->projectName)) {
            throw InvalidTaskProjectException::exactlyOneRequired();
        }
        if (null === $command->projectName) {
            return null;
        }

        $name = trim($command->projectName);
        if ('' === $name) {
            throw InvalidTaskProjectException::blankName();
        }
        // Same constraints as a project created through ProjectManagement.
        $violations = $this->validator->validate(new Project($name));
        if (\count($violations) > 0) {
            throw InvalidTaskProjectException::invalidName((string) $violations->get(0)->getMessage());
        }

        return $name;
    }

    /**
     * @param \Closure(Team): void|null $teamGuard
     */
    private function lockActiveTeam(int $teamId, ?\Closure $teamGuard = null): Team
    {
        $team = $this->teams->find($teamId);
        if (null === $team) {
            throw InvalidTaskTeamException::notFound($teamId);
        }

        // Locked through the repository: a team deleted meanwhile is reported (EntityManager::refresh()
        // would leave a stale entity).
        if ([] === $this->teams->lockByIds([$teamId])) {
            throw InvalidTaskTeamException::notFound($teamId);
        }
        // The row is locked: reloads the team with its members (guard), `archived`...
        $this->entityManager->refresh($team);
        if (null !== $teamGuard) {
            $teamGuard($team);
        }
        if ($team->isArchived()) {
            throw InvalidTaskTeamException::archived($team->getName());
        }

        return $team;
    }

    /** Must be called with the team row locked: the association cannot vanish afterwards. */
    private function lockUsableType(int $typeId, Team $team): TaskType
    {
        $type = $this->taskTypes->find($typeId);
        if (null === $type) {
            throw InvalidTaskTypeException::notFound($typeId);
        }

        $this->entityManager->refresh($type, LockMode::PESSIMISTIC_READ);
        if ($type->isDeleted()) {
            throw InvalidTaskTypeException::deleted($type->getName());
        }
        if (!$this->associations->isAssociated($team, $type)) {
            throw InvalidTaskTypeException::notAssociated($type->getName(), $team->getName());
        }

        return $type;
    }

    /** Must be called inside the transaction: the project row is share-locked, then checked on its locked state. */
    private function activeProjectById(int $projectId): Project
    {
        if (null === $this->projects->find($projectId)) {
            throw InvalidTaskProjectException::notFound($projectId);
        }
        // FOR SHARE: a concurrent deletion / archiving (FOR UPDATE) waits for this transaction or
        // has committed, in which case the reloaded state shows it.
        $project = $this->projects->lockById($projectId);
        if (null === $project) {
            throw InvalidTaskProjectException::notFound($projectId);
        }
        if ($project->isArchived()) {
            throw InvalidTaskProjectException::archived($project->getName());
        }

        return $project;
    }

    /** Must be called under the name lock: the returned new project is persisted by the caller. */
    private function activeProjectByName(string $name): Project
    {
        $project = $this->projects->findOneByNameCaseInsensitive($name);
        if (null === $project) {
            return new Project($name);
        }
        // Share-locked and reloaded: archived or deleted since the read above (then created anew, under the name lock).
        $project = $this->projects->lockById((int) $project->getId());
        if (null === $project) {
            return new Project($name);
        }
        if ($project->isArchived()) {
            throw InvalidTaskProjectException::archived($project->getName());
        }

        return $project;
    }

    /**
     * @template T
     *
     * @param \Closure(): T $operation
     *
     * @return T
     */
    private function inTransaction(\Closure $operation): mixed
    {
        // Explicit DBAL transaction rather than wrapInTransaction(), which closes the
        // EntityManager on any exception, refusals included.
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $result = $operation();
            $connection->commit();

            return $result;
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }
    }
}
