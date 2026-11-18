<?php

namespace App\Service\Project;

use App\Domain\Project\Exception\ProjectHasTasksException;
use App\Domain\Project\Exception\ProjectNameAlreadyUsedException;
use App\Entity\Project;
use App\Repository\ProjectRepository;
use App\Repository\SprintOccurrenceRepository;
use App\Repository\TaskRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Project use cases: single entry point for creating, renaming, changing the URL of,
 * deleting, archiving, reactivating and searching projects (API and, later, MCP and task
 * creation). Every operation flushes; refused operations change nothing.
 *
 * - Names are unique case-insensitively after trim, archived projects included (a project
 *   may be renamed to another case of its own name). Checked here under the ProjectNameLock
 *   lock on the lowercased name (also taken by TaskCreation when it creates a project by
 *   name), so concurrent creations/renames to the same name are serialized; the unique index on LOWER(name) (migration only, see docs/architecture.md)
 *   is the last safeguard.
 * - Deletion is physical and only allowed when no task (archived ones included) references
 *   the project, nor a closed sprint occurrence that froze it (TASK 156). Archiving is logical, allowed with or without tasks, and touches nothing
 *   else. Archiving and reactivating are idempotent and take the project row lock (FOR UPDATE),
 *   serializing with the task creations / project changes that share-lock the project (TASK 196).
 */
final class ProjectManagement
{
    /** Maximum number of projects returned by search() (autocomplete). */
    public const int SEARCH_LIMIT = 20;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
        private readonly ProjectNameLock $nameLock,
        private readonly ProjectRepository $projects,
        private readonly TaskRepository $tasks,
        private readonly SprintOccurrenceRepository $occurrences,
    ) {
    }

    /** Archived projects too (histories). */
    public function find(int $id): ?Project
    {
        return $this->projects->find($id);
    }

    /**
     * @return list<Project> active projects (all projects when $includeArchived), ordered by name
     */
    public function list(bool $includeArchived = false): array
    {
        return $this->projects->findAllOrderedByName($includeArchived);
    }

    /**
     * Autocomplete for new tasks: active projects (archived ones too when $includeArchived)
     * whose name contains the (trimmed) query case-insensitively, LIKE wildcards taken
     * literally, ordered by name, at most SEARCH_LIMIT.
     *
     * @return list<Project>
     */
    public function search(string $query, bool $includeArchived = false): array
    {
        return $this->projects->searchByName(trim($query), self::SEARCH_LIMIT, $includeArchived);
    }

    /**
     * @param ?string $url trimmed; null or '' means "no URL"
     *
     * @throws ValidationFailedException        when the (trimmed) name or the URL is invalid
     * @throws ProjectNameAlreadyUsedException when another project uses this name
     */
    public function create(string $name, ?string $url = null): Project
    {
        $project = new Project(trim($name), $url);
        $this->validate($project);

        $this->withNameLock($project->getName(), function () use ($project): void {
            if ($this->projects->isNameUsed($project->getName())) {
                throw ProjectNameAlreadyUsedException::forName($project->getName());
            }

            $this->entityManager->persist($project);
            $this->flush($project);
        });

        return $project;
    }

    /**
     * Archived projects can be renamed too (they stay archived).
     *
     * @throws ValidationFailedException        when the (trimmed) name is invalid; nothing is changed
     * @throws ProjectNameAlreadyUsedException when another project uses this name; nothing is changed
     */
    public function rename(Project $project, string $name): void
    {
        $this->update($project, $name, false);
    }

    /**
     * @param ?string $url trimmed; null or '' clears the URL
     *
     * @throws ValidationFailedException when the URL is invalid; nothing is changed
     */
    public function changeUrl(Project $project, ?string $url): void
    {
        $this->update($project, null, true, $url);
    }

    /**
     * Atomic update of the name and/or URL: either everything is saved or nothing changes.
     *
     * @param ?string $name      new name (trimmed), null to keep it
     * @param bool    $changeUrl whether $url replaces the URL (null or '' clears it)
     *
     * @throws ValidationFailedException        when the name or the URL is invalid
     * @throws ProjectNameAlreadyUsedException when another project uses the new name
     */
    public function update(Project $project, ?string $name, bool $changeUrl, ?string $url = null): void
    {
        $previousName = $project->getName();
        $previousUrl = $project->getUrl();
        $restore = static function () use ($project, $previousName, $previousUrl): void {
            $project->rename($previousName);
            $project->setUrl($previousUrl);
        };

        if (null !== $name) {
            $project->rename(trim($name));
        }
        if ($changeUrl) {
            $project->setUrl($url);
        }

        try {
            $this->validate($project);
        } catch (ValidationFailedException $exception) {
            $restore();

            throw $exception;
        }

        if (null === $name) {
            $this->flush($project);

            return;
        }

        try {
            $this->withNameLock($project->getName(), function () use ($project): void {
                if ($this->projects->isNameUsed($project->getName(), $project)) {
                    throw ProjectNameAlreadyUsedException::forName($project->getName());
                }

                $this->flush($project);
            });
        } catch (ProjectNameAlreadyUsedException $exception) {
            $restore();

            throw $exception;
        }
    }

    /**
     * The project row is locked (SELECT ... FOR UPDATE) while checking, so a task created
     * concurrently is either seen by the check or waits for the deletion (and then fails
     * on its foreign key).
     *
     * @throws ProjectHasTasksException when tasks (archived ones included) reference the project
     */
    public function delete(Project $project): void
    {
        // Explicit DBAL transaction rather than wrapInTransaction(), which closes the
        // EntityManager on any exception, refusals included.
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $this->entityManager->lock($project, LockMode::PESSIMISTIC_WRITE);

            if ($this->tasks->existsByProject($project) || $this->occurrences->existsByProjectAtClosing($project)) {
                throw ProjectHasTasksException::forProject($project->getName());
            }

            $this->entityManager->remove($project);
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }
    }

    /** Logical archiving, with or without tasks: tasks keep their project. Idempotent. */
    public function archive(Project $project): void
    {
        $this->withProjectLocked($project, static fn (Project $locked) => $locked->archive());
    }

    /** Idempotent. */
    public function reactivate(Project $project): void
    {
        $this->withProjectLocked($project, static fn (Project $locked) => $locked->reactivate());
    }

    /**
     * Applies $change to the project row locked FOR UPDATE (TASK 196), so that it is serialized
     * with the task creations / project changes checking the project active under FOR SHARE.
     * The project deleted meanwhile is left alone (nothing to change). Explicit DBAL transaction
     * rather than wrapInTransaction() (see delete()).
     *
     * @param \Closure(Project): void $change
     */
    private function withProjectLocked(Project $project, \Closure $change): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $locked = $this->projects->lockById((int) $project->getId(), LockMode::PESSIMISTIC_WRITE);
            if (null !== $locked) {
                $change($locked);
                $this->entityManager->flush();
            }
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }
    }

    /**
     * @param callable(): void $operation
     */
    private function withNameLock(string $name, callable $operation): void
    {
        $this->nameLock->run($name, $operation(...));
    }

    /**
     * Translates a violation of the LOWER(name) unique index (a name taken by a writer that
     * bypassed the lock) into the domain exception. The EntityManager is closed by then.
     */
    private function flush(Project $project): void
    {
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $exception) {
            throw ProjectNameAlreadyUsedException::forName($project->getName(), $exception);
        }
    }

    private function validate(Project $project): void
    {
        $violations = $this->validator->validate($project);
        if (\count($violations) > 0) {
            throw new ValidationFailedException($project, $violations);
        }
    }
}
