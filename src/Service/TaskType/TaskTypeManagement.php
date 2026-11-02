<?php

namespace App\Service\TaskType;

use App\Domain\TaskType\Exception\TaskTypeNameAlreadyUsedException;
use App\Entity\TaskType;
use App\Repository\TaskTypeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Global task type use cases: listing, creating and renaming types (API and, later, MCP).
 * Deletion (soft delete) stays in TaskTypeDeletion. Every operation flushes; refused
 * operations change nothing.
 *
 * Names are unique case-insensitively after trim among NON-deleted types (a soft-deleted
 * type frees its name; a type may be renamed to another case of its own name). The rule is
 * enforced here only, under a symfony/lock lock on the lowercased name so that concurrent
 * creations/renames to the same name are serialized: there is deliberately no database
 * unique index (see docs/architecture.md, "Task types").
 */
final class TaskTypeManagement
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
        private readonly LockFactory $lockFactory,
        private readonly TaskTypeRepository $taskTypes,
    ) {
    }

    /**
     * @return list<TaskType> non-deleted types, ordered by name
     */
    public function list(): array
    {
        return $this->taskTypes->findActive();
    }

    /** Null for unknown and soft-deleted types (deletion is definitive). */
    public function find(int $id): ?TaskType
    {
        return $this->taskTypes->findActiveById($id);
    }

    /**
     * @throws ValidationFailedException         when the (trimmed) name is invalid
     * @throws TaskTypeNameAlreadyUsedException when a non-deleted type uses this name
     */
    public function create(string $name): TaskType
    {
        $taskType = new TaskType(trim($name));
        $this->validate($taskType);

        $this->withNameLock($taskType->getName(), function () use ($taskType): void {
            if ($this->taskTypes->isNameUsedByActiveType($taskType->getName())) {
                throw TaskTypeNameAlreadyUsedException::forName($taskType->getName());
            }

            $this->entityManager->persist($taskType);
            $this->entityManager->flush();
        });

        return $taskType;
    }

    /**
     * @throws ValidationFailedException         when the (trimmed) name is invalid; nothing is changed
     * @throws TaskTypeNameAlreadyUsedException when another non-deleted type uses this name; nothing is changed
     */
    public function rename(TaskType $taskType, string $name): void
    {
        $previousName = $taskType->getName();
        $taskType->rename(trim($name));

        try {
            $this->validate($taskType);

            $this->withNameLock($taskType->getName(), function () use ($taskType): void {
                if ($this->taskTypes->isNameUsedByActiveType($taskType->getName(), $taskType)) {
                    throw TaskTypeNameAlreadyUsedException::forName($taskType->getName());
                }

                $this->entityManager->flush();
            });
        } catch (ValidationFailedException|TaskTypeNameAlreadyUsedException $exception) {
            $taskType->rename($previousName);

            throw $exception;
        }
    }

    /**
     * @param callable(): void $operation
     */
    private function withNameLock(string $name, callable $operation): void
    {
        $lock = $this->lockFactory->createLock('task-type-name-'.hash('sha256', mb_strtolower($name)));
        $lock->acquire(true);

        try {
            $operation();
        } finally {
            $lock->release();
        }
    }

    private function validate(TaskType $taskType): void
    {
        $violations = $this->validator->validate($taskType);
        if (\count($violations) > 0) {
            throw new ValidationFailedException($taskType, $violations);
        }
    }
}
