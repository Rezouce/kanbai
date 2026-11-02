<?php

namespace App\Tests\Integration\Sprint;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Domain\Sprint\ExpectedStatus;
use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Repository\SprintOccurrenceRepository;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Contract (TASK 011):
 * - SprintOccurrence: one per (sprint, task) participation, unique at DB level. sprint, task and
 *   typeAtEntry are non-null foreign keys ON DELETE RESTRICT (sprints are never deleted, a task that
 *   participated in a sprint is archived instead of deleted, the original type stays in the history).
 * - The snapshot (statusAtStart, plannedStoryPoints, initialTotalStoryPoints, expectedStatus, typeAtEntry,
 *   addedAfterStart) and the closing data are persisted and never follow later changes of the task.
 * - SprintOccurrenceRepository:
 *   - findBySprint(Sprint): list<SprintOccurrence>, ordered by addedAt then id;
 *   - findNotPlanned(Sprint): list<SprintOccurrence>, only those added after the start, same order;
 *   - findByTask(Task): list<SprintOccurrence>, ordered by sprint startedAt.
 */
final class SprintOccurrencePersistenceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Project $project;
    private Team $team;
    private TaskType $type;
    private Developer $creator;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $this->project = new Project('Kanbai');
        $this->team = new Team('Backend');
        $this->type = new TaskType('Task 011 test type');
        $this->creator = new Developer('creator@example.com', 'Creator');
        $this->creator->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($this->project);
        $this->entityManager->persist($this->team);
        $this->entityManager->persist($this->type);
        $this->entityManager->persist($this->creator);
        $this->entityManager->flush();
    }

    private function persistTask(string $title, ?float $storyPoints = null, ?Project $project = null): Task
    {
        $task = new Task($title, $project ?? $this->project, $this->team, $this->type, $this->creator);
        $task->setStoryPoints($storyPoints);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return $task;
    }

    private function persistSprint(int $number, string $startedAt, ?string $endedAt = null): Sprint
    {
        $sprint = new Sprint($this->team, $number, sprintf('Sprint %d - Backend', $number), new \DateTimeImmutable($startedAt, new \DateTimeZone('UTC')));
        if (null !== $endedAt) {
            $sprint->close(new \DateTimeImmutable($endedAt, new \DateTimeZone('UTC')));
        }
        $this->entityManager->persist($sprint);
        $this->entityManager->flush();

        return $sprint;
    }

    private function persist(SprintOccurrence $occurrence): SprintOccurrence
    {
        $this->entityManager->persist($occurrence);
        $this->entityManager->flush();

        return $occurrence;
    }

    private function reloadOccurrence(int $id): SprintOccurrence
    {
        $this->entityManager->clear();
        $occurrence = $this->entityManager->find(SprintOccurrence::class, $id);
        self::assertNotNull($occurrence);

        return $occurrence;
    }

    private function repository(): SprintOccurrenceRepository
    {
        $repository = $this->entityManager->getRepository(SprintOccurrence::class);
        self::assertInstanceOf(SprintOccurrenceRepository::class, $repository);

        return $repository;
    }

    /**
     * @param list<SprintOccurrence> $occurrences
     *
     * @return list<int|null>
     */
    private static function ids(array $occurrences): array
    {
        return array_map(static fn (SprintOccurrence $occurrence): ?int => $occurrence->getId(), $occurrences);
    }

    /**
     * @param array<string, mixed> $values field name => raw DB value
     */
    private function updateTaskRow(Task $task, array $values): void
    {
        $metadata = $this->entityManager->getClassMetadata(Task::class);
        $columns = [];
        foreach ($values as $field => $value) {
            $column = $metadata->hasAssociation($field) ? $metadata->getSingleAssociationJoinColumnName($field) : $metadata->getColumnName($field);
            $columns[$column] = $value;
        }

        $this->entityManager->getConnection()->update($metadata->getTableName(), $columns, ['id' => $task->getId()]);
    }

    public function testPlannedOccurrenceIsPersistedWithItsSnapshot(): void
    {
        $task = $this->persistTask('Implement the login page', 5.0);
        $sprint = $this->persistSprint(1, '2026-03-02 09:00:00');
        $occurrence = $this->persist(SprintOccurrence::planned($sprint, $task, 3.5));
        $addedAt = $occurrence->getAddedAt();

        self::assertIsInt($occurrence->getId());

        $reloaded = $this->reloadOccurrence($occurrence->getId());

        self::assertSame($sprint->getId(), $reloaded->getSprint()->getId());
        self::assertSame($task->getId(), $reloaded->getTask()->getId());
        self::assertFalse($reloaded->isAddedAfterStart());
        self::assertSame(TaskStatus::ToDo, $reloaded->getStatusAtStart());
        self::assertSame(3.5, $reloaded->getPlannedStoryPoints());
        self::assertSame(5.0, $reloaded->getInitialTotalStoryPoints());
        self::assertSame(ExpectedStatus::InProgress, $reloaded->getExpectedStatus());
        self::assertSame($this->type->getId(), $reloaded->getTypeAtEntry()->getId());
        self::assertEquals($addedAt, $reloaded->getAddedAt());
        self::assertSame('UTC', $reloaded->getAddedAt()->getTimezone()->getName());
        self::assertNull($reloaded->getStatusAtEnd());
        self::assertNull($reloaded->getDoneStoryPoints());
        self::assertNull($reloaded->getRevisedRemainingStoryPoints());
        self::assertNull($reloaded->getClosingComment());
    }

    public function testNotPlannedOccurrenceIsPersistedAsSuch(): void
    {
        $task = $this->persistTask('Hotfix', 2.0);
        $sprint = $this->persistSprint(1, '2026-03-02 09:00:00');
        $occurrence = $this->persist(SprintOccurrence::addedDuringSprint($sprint, $task));

        $reloaded = $this->reloadOccurrence($occurrence->getId());

        self::assertTrue($reloaded->isAddedAfterStart());
        self::assertNull($reloaded->getStatusAtStart());
        self::assertNull($reloaded->getPlannedStoryPoints());
        self::assertSame(2.0, $reloaded->getInitialTotalStoryPoints());
        self::assertSame(ExpectedStatus::NotPlanned, $reloaded->getExpectedStatus());
        self::assertSame($this->type->getId(), $reloaded->getTypeAtEntry()->getId());
    }

    public function testClosingDataIsPersisted(): void
    {
        $task = $this->persistTask('Implement the login page', 8.0);
        $sprint = $this->persistSprint(1, '2026-03-02 09:00:00');
        $occurrence = $this->persist(SprintOccurrence::planned($sprint, $task, 5.0));

        $reloaded = $this->reloadOccurrence($occurrence->getId());
        $reloaded->recordClosing(TaskStatus::InProgress, 4.5, 6.0, 'Harder than expected');
        $this->entityManager->flush();

        $again = $this->reloadOccurrence($occurrence->getId());

        self::assertSame(TaskStatus::InProgress, $again->getStatusAtEnd());
        self::assertSame(4.5, $again->getDoneStoryPoints());
        self::assertSame(6.0, $again->getRevisedRemainingStoryPoints());
        self::assertSame('Harder than expected', $again->getClosingComment());
        self::assertSame(TaskStatus::ToDo, $again->getStatusAtStart());
        self::assertSame(5.0, $again->getPlannedStoryPoints());
        self::assertSame(8.0, $again->getInitialTotalStoryPoints());
    }

    public function testLaterChangesOfTheTaskDoNotAlterTheStoredSnapshot(): void
    {
        $task = $this->persistTask('Implement the login page', 5.0);
        $sprint = $this->persistSprint(1, '2026-03-02 09:00:00');
        $occurrence = $this->persist(SprintOccurrence::planned($sprint, $task, 3.0));

        $task->setTitle('Renamed task');
        $task->setStoryPoints(13.0);
        $this->entityManager->flush();

        // Neither status transitions nor type reassignment exist yet: change the row directly.
        $newType = new TaskType('Task 011 replacement type');
        $this->entityManager->persist($newType);
        $this->entityManager->flush();
        $this->updateTaskRow($task, ['status' => TaskStatus::Done->value, 'type' => $newType->getId()]);

        $reloaded = $this->reloadOccurrence($occurrence->getId());

        self::assertSame('Renamed task', $reloaded->getTask()->getTitle());
        self::assertSame(13.0, $reloaded->getTask()->getStoryPoints());
        self::assertSame(TaskStatus::Done, $reloaded->getTask()->getStatus());
        self::assertSame($newType->getId(), $reloaded->getTask()->getType()->getId());

        self::assertSame(TaskStatus::ToDo, $reloaded->getStatusAtStart());
        self::assertSame(5.0, $reloaded->getInitialTotalStoryPoints());
        self::assertSame(3.0, $reloaded->getPlannedStoryPoints());
        self::assertSame(ExpectedStatus::InProgress, $reloaded->getExpectedStatus());
        self::assertSame($this->type->getId(), $reloaded->getTypeAtEntry()->getId());
    }

    public function testTheOriginalTypeIsKeptAfterReassignmentAndSoftDeletion(): void
    {
        $task = $this->persistTask('Implement the login page', 5.0);
        $sprint = $this->persistSprint(1, '2026-03-02 09:00:00');
        $occurrence = $this->persist(SprintOccurrence::planned($sprint, $task, 5.0));

        $newType = new TaskType('Task 011 replacement type');
        $this->entityManager->persist($newType);
        $this->entityManager->flush();
        $this->updateTaskRow($task, ['type' => $newType->getId()]);
        $this->type->markAsDeleted();
        $this->entityManager->flush();

        $reloaded = $this->reloadOccurrence($occurrence->getId());

        self::assertSame($this->type->getId(), $reloaded->getTypeAtEntry()->getId());
        self::assertSame('Task 011 test type', $reloaded->getTypeAtEntry()->getName());
        self::assertTrue($reloaded->getTypeAtEntry()->isDeleted());
    }

    public function testATaskHasADistinctOccurrenceInEachSprintItParticipatedIn(): void
    {
        $task = $this->persistTask('Implement the login page', 8.0);
        $first = $this->persistSprint(1, '2026-01-05 09:00:00');
        $firstOccurrence = $this->persist(SprintOccurrence::planned($first, $task, 5.0));
        $firstOccurrence->recordClosing(TaskStatus::InProgress, 5.0, 3.0, null);
        $first->close(new \DateTimeImmutable('2026-01-19 17:00:00', new \DateTimeZone('UTC')));
        $this->entityManager->flush();

        // No status transition exists yet: change the row directly, then refresh the managed task.
        $this->updateTaskRow($task, ['status' => TaskStatus::InProgress->value, 'storyPoints' => 3.0]);
        $this->entityManager->refresh($task);
        self::assertSame(TaskStatus::InProgress, $task->getStatus());
        $second = $this->persistSprint(2, '2026-01-19 18:00:00');
        $secondOccurrence = $this->persist(SprintOccurrence::planned($second, $task, 3.0));

        $this->entityManager->clear();
        $occurrences = $this->repository()->findByTask($this->entityManager->find(Task::class, $task->getId()));

        self::assertSame([$firstOccurrence->getId(), $secondOccurrence->getId()], self::ids($occurrences));
        [$a, $b] = $occurrences;

        self::assertSame($first->getId(), $a->getSprint()->getId());
        self::assertSame(TaskStatus::ToDo, $a->getStatusAtStart());
        self::assertSame(8.0, $a->getInitialTotalStoryPoints());
        self::assertSame(5.0, $a->getPlannedStoryPoints());
        self::assertSame(ExpectedStatus::InProgress, $a->getExpectedStatus());
        self::assertSame(TaskStatus::InProgress, $a->getStatusAtEnd());
        self::assertSame(5.0, $a->getDoneStoryPoints());
        self::assertSame(3.0, $a->getRevisedRemainingStoryPoints());

        self::assertSame($second->getId(), $b->getSprint()->getId());
        self::assertSame(TaskStatus::InProgress, $b->getStatusAtStart());
        self::assertSame(3.0, $b->getInitialTotalStoryPoints());
        self::assertSame(3.0, $b->getPlannedStoryPoints());
        self::assertSame(ExpectedStatus::Done, $b->getExpectedStatus());
        self::assertNull($b->getStatusAtEnd());
        self::assertNull($b->getDoneStoryPoints());
    }

    public function testFindByTaskIsOrderedBySprintStartDate(): void
    {
        $task = $this->persistTask('Implement the login page', 8.0);
        $other = $this->persistTask('Another task', 1.0);
        // The later sprint and its occurrence are stored first: the order must come from the sprint start date.
        $later = $this->persistSprint(2, '2026-02-02 09:00:00');
        $earlier = $this->persistSprint(1, '2026-01-05 09:00:00', '2026-01-19 17:00:00');
        $laterOccurrence = $this->persist(SprintOccurrence::planned($later, $task, 3.0));
        $this->persist(SprintOccurrence::planned($later, $other, 1.0));
        $earlierOccurrence = $this->persist(SprintOccurrence::planned($earlier, $task, 5.0));

        $occurrences = $this->repository()->findByTask($task);

        self::assertSame([$earlierOccurrence->getId(), $laterOccurrence->getId()], self::ids($occurrences));
    }

    public function testFindByTaskReturnsAnEmptyListForATaskThatNeverParticipated(): void
    {
        $task = $this->persistTask('Implement the login page', 8.0);

        self::assertSame([], $this->repository()->findByTask($task));
    }

    public function testASprintCanContainTasksFromSeveralProjects(): void
    {
        $otherProject = new Project('Website');
        $this->entityManager->persist($otherProject);
        $this->entityManager->flush();
        $kanbaiTask = $this->persistTask('Kanbai task', 3.0);
        $websiteTask = $this->persistTask('Website task', 2.0, $otherProject);
        $sprint = $this->persistSprint(1, '2026-03-02 09:00:00');
        $first = $this->persist(SprintOccurrence::planned($sprint, $kanbaiTask, 3.0));
        $second = $this->persist(SprintOccurrence::planned($sprint, $websiteTask, 2.0));

        $this->entityManager->clear();
        $occurrences = $this->repository()->findBySprint($this->entityManager->find(Sprint::class, $sprint->getId()));

        self::assertSame([$first->getId(), $second->getId()], self::ids($occurrences));
        self::assertSame(
            [$this->project->getId(), $otherProject->getId()],
            array_map(static fn (SprintOccurrence $occurrence): ?int => $occurrence->getTask()->getProject()->getId(), $occurrences),
        );
    }

    public function testTasksAddedAfterTheStartAreIdentifiable(): void
    {
        $planned = $this->persistTask('Planned task', 3.0);
        $added = $this->persistTask('Added task', 1.0);
        $addedLater = $this->persistTask('Added later task', 2.0);
        $sprint = $this->persistSprint(1, '2026-03-02 09:00:00');
        $otherSprint = $this->persistSprint(2, '2026-01-05 09:00:00', '2026-01-19 17:00:00');
        $plannedOccurrence = $this->persist(SprintOccurrence::planned($sprint, $planned, 3.0));
        $addedOccurrence = $this->persist(SprintOccurrence::addedDuringSprint($sprint, $added));
        $addedLaterOccurrence = $this->persist(SprintOccurrence::addedDuringSprint($sprint, $addedLater));
        // Not planned in another sprint: must not leak into this sprint's results.
        $this->persist(SprintOccurrence::addedDuringSprint($otherSprint, $planned));

        $this->entityManager->clear();
        $managedSprint = $this->entityManager->find(Sprint::class, $sprint->getId());
        self::assertNotNull($managedSprint);

        self::assertSame(
            [$plannedOccurrence->getId(), $addedOccurrence->getId(), $addedLaterOccurrence->getId()],
            self::ids($this->repository()->findBySprint($managedSprint)),
        );
        self::assertSame(
            [$addedOccurrence->getId(), $addedLaterOccurrence->getId()],
            self::ids($this->repository()->findNotPlanned($managedSprint)),
        );
    }

    public function testATaskAppearsAtMostOnceInASprint(): void
    {
        $task = $this->persistTask('Implement the login page', 3.0);
        $sprint = $this->persistSprint(1, '2026-03-02 09:00:00');
        $this->persist(SprintOccurrence::planned($sprint, $task, 3.0));

        $this->expectException(UniqueConstraintViolationException::class);

        $this->persist(SprintOccurrence::addedDuringSprint($sprint, $task));
    }

    public function testATaskThatParticipatedInASprintCannotBeDeleted(): void
    {
        $task = $this->persistTask('Implement the login page', 3.0);
        $sprint = $this->persistSprint(1, '2026-03-02 09:00:00');
        $this->persist(SprintOccurrence::planned($sprint, $task, 3.0));

        $this->expectException(ForeignKeyConstraintViolationException::class);

        $this->entityManager->getConnection()->delete(
            $this->entityManager->getClassMetadata(Task::class)->getTableName(),
            ['id' => $task->getId()],
        );
    }

    public function testASprintWithOccurrencesCannotBeDeleted(): void
    {
        $task = $this->persistTask('Implement the login page', 3.0);
        $sprint = $this->persistSprint(1, '2026-03-02 09:00:00');
        $this->persist(SprintOccurrence::planned($sprint, $task, 3.0));

        $this->expectException(ForeignKeyConstraintViolationException::class);

        $this->entityManager->getConnection()->delete(
            $this->entityManager->getClassMetadata(Sprint::class)->getTableName(),
            ['id' => $sprint->getId()],
        );
    }

    public function testTheTypeAtEntryCannotBeDeletedEvenOnceNoTaskUsesIt(): void
    {
        $task = $this->persistTask('Implement the login page', 3.0);
        $sprint = $this->persistSprint(1, '2026-03-02 09:00:00');
        $this->persist(SprintOccurrence::planned($sprint, $task, 3.0));
        $newType = new TaskType('Task 011 replacement type');
        $this->entityManager->persist($newType);
        $this->entityManager->flush();
        $this->updateTaskRow($task, ['type' => $newType->getId()]);

        $this->expectException(ForeignKeyConstraintViolationException::class);

        $this->entityManager->getConnection()->delete(
            $this->entityManager->getClassMetadata(TaskType::class)->getTableName(),
            ['id' => $this->type->getId()],
        );
    }

    public function testSprintOccurrenceMapping(): void
    {
        $metadata = $this->entityManager->getClassMetadata(SprintOccurrence::class);

        $nullableFields = [
            'statusAtStart' => true,
            'statusAtEnd' => true,
            'plannedStoryPoints' => true,
            'initialTotalStoryPoints' => true,
            'expectedStatus' => false,
            'doneStoryPoints' => true,
            'revisedRemainingStoryPoints' => true,
            'closingComment' => true,
            'addedAfterStart' => false,
            'addedAt' => false,
        ];
        foreach ($nullableFields as $field => $nullable) {
            self::assertTrue($metadata->hasField($field), $field);
            self::assertSame($nullable, $metadata->isNullable($field), $field);
        }

        self::assertSame(TaskStatus::class, $metadata->getFieldMapping('statusAtStart')->enumType);
        self::assertSame(TaskStatus::class, $metadata->getFieldMapping('statusAtEnd')->enumType);
        self::assertSame(ExpectedStatus::class, $metadata->getFieldMapping('expectedStatus')->enumType);
        self::assertSame(UtcDateTimeImmutableMicroType::NAME, $metadata->getTypeOfField('addedAt'));

        $expected = [
            'sprint' => Sprint::class,
            'task' => Task::class,
            'typeAtEntry' => TaskType::class,
        ];
        foreach ($expected as $association => $target) {
            self::assertTrue($metadata->isSingleValuedAssociation($association), $association);
            self::assertSame($target, $metadata->getAssociationTargetClass($association), $association);
            $joinColumns = $metadata->getAssociationMapping($association)->joinColumns;
            self::assertCount(1, $joinColumns, $association);
            self::assertFalse($joinColumns[0]->nullable ?? true, $association);
        }
    }
}
