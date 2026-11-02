<?php

namespace App\Tests\Integration\Task;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskAssignment;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Repository\TaskRepository;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TaskPersistenceTest extends KernelTestCase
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
        $this->team = new Team('Core');
        $this->type = new TaskType('Task 006 test type');
        $this->creator = $this->newDeveloper('creator@example.com', 'Creator');
        $this->entityManager->persist($this->project);
        $this->entityManager->persist($this->team);
        $this->entityManager->persist($this->type);
        $this->entityManager->flush();
    }

    private function newDeveloper(string $email, string $name): Developer
    {
        $developer = new Developer($email, $name);
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    private function persistTask(string $title = 'Fix the login page', ?Team $team = null): Task
    {
        $task = new Task($title, $this->project, $team ?? $this->team, $this->type, $this->creator);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return $task;
    }

    private function reload(int $id): Task
    {
        $this->entityManager->clear();
        $task = $this->entityManager->find(Task::class, $id);
        self::assertNotNull($task);

        return $task;
    }

    /**
     * @return list<int|null>
     */
    private static function assigneeIds(Task $task): array
    {
        return array_map(static fn (Developer $developer): ?int => $developer->getId(), $task->getAssignees());
    }

    private function countRows(string $entityClass, string $where, int $id): int
    {
        $metadata = $this->entityManager->getClassMetadata($entityClass);

        return (int) $this->entityManager->getConnection()->fetchOne(
            sprintf('SELECT COUNT(*) FROM %s WHERE %s = ?', $metadata->getTableName(), $where),
            [$id],
        );
    }

    public function testIdIsGeneratedOnPersistAndUnique(): void
    {
        $first = $this->persistTask('First');
        $second = $this->persistTask('Second');

        self::assertIsInt($first->getId());
        self::assertGreaterThan(0, $first->getId());
        self::assertIsInt($second->getId());
        self::assertNotSame($first->getId(), $second->getId());
    }

    public function testMandatoryFieldsAndDefaultsArePersisted(): void
    {
        $id = $this->persistTask()->getId();

        $reloaded = $this->reload($id);

        self::assertSame('Fix the login page', $reloaded->getTitle());
        self::assertSame($this->project->getId(), $reloaded->getProject()->getId());
        self::assertSame($this->team->getId(), $reloaded->getTeam()->getId());
        self::assertSame($this->type->getId(), $reloaded->getType()->getId());
        self::assertSame($this->creator->getId(), $reloaded->getCreator()->getId());
        self::assertSame(TaskStatus::ToDo, $reloaded->getStatus());
        self::assertNull($reloaded->getDescription());
        self::assertNull($reloaded->getDod());
        self::assertNull($reloaded->getStoryPoints());
        self::assertFalse($reloaded->isBlocked());
        self::assertFalse($reloaded->isArchived());
        self::assertNull($reloaded->getArchivedAt());
        self::assertSame([], $reloaded->getAssignees());
    }

    public function testStatusIsStoredAsItsEnumValue(): void
    {
        $task = $this->persistTask();
        $metadata = $this->entityManager->getClassMetadata(Task::class);

        $stored = $this->entityManager->getConnection()->fetchOne(
            sprintf('SELECT %s FROM %s WHERE id = ?', $metadata->getColumnName('status'), $metadata->getTableName()),
            [$task->getId()],
        );

        self::assertSame('todo', $stored);
    }

    public function testRichDescriptionAndDodRoundTripExactly(): void
    {
        // Keys deliberately not in alphabetical order: the structure must be kept as is.
        $description = [
            'type' => 'doc',
            'content' => [
                ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Context']]],
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Bold ', 'marks' => [['type' => 'bold']]],
                    ['type' => 'text', 'text' => 'link', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.com', 'target' => '_blank']]]],
                ]],
                ['type' => 'image', 'attrs' => ['src' => 'attachments/42', 'alt' => 'Screenshot', 'title' => null]],
            ],
        ];
        $dod = [
            'type' => 'doc',
            'content' => [
                ['type' => 'orderedList', 'attrs' => ['start' => 1], 'content' => [
                    ['type' => 'listItem', 'content' => [
                        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'php bin/phpunit passes — é ü 漢字']]],
                    ]],
                ]],
            ],
        ];

        $task = new Task('Fix the login page', $this->project, $this->team, $this->type, $this->creator);
        $task->setDescription($description);
        $task->setDod($dod);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        $reloaded = $this->reload($task->getId());

        self::assertSame($description, $reloaded->getDescription());
        self::assertSame($dod, $reloaded->getDod());
    }

    public function testDescriptionAndDodCanBeClearedAfterBeingSet(): void
    {
        $task = new Task('Fix the login page', $this->project, $this->team, $this->type, $this->creator);
        $task->setDescription(['type' => 'doc', 'content' => []]);
        $task->setDod(['type' => 'doc', 'content' => []]);
        $this->entityManager->persist($task);
        $this->entityManager->flush();
        $id = $task->getId();

        $reloaded = $this->reload($id);
        self::assertSame(['type' => 'doc', 'content' => []], $reloaded->getDescription());

        $reloaded->setDescription(null);
        $reloaded->setDod(null);
        $this->entityManager->flush();

        $again = $this->reload($id);
        self::assertNull($again->getDescription());
        self::assertNull($again->getDod());
    }

    public function testStoryPointsPersistDecimalsZeroAndNull(): void
    {
        $task = $this->persistTask();
        $id = $task->getId();

        $task->setStoryPoints(2.5);
        $this->entityManager->flush();
        self::assertSame(2.5, $this->reload($id)->getStoryPoints());

        $reloaded = $this->entityManager->find(Task::class, $id);
        $reloaded->setStoryPoints(0.0);
        $this->entityManager->flush();
        self::assertSame(0.0, $this->reload($id)->getStoryPoints());

        $reloaded = $this->entityManager->find(Task::class, $id);
        $reloaded->setStoryPoints(null);
        $this->entityManager->flush();
        self::assertNull($this->reload($id)->getStoryPoints());
    }

    public function testBacklogPositionIsPersisted(): void
    {
        $task = $this->persistTask();
        $task->setBacklogPosition(12);
        $this->entityManager->flush();

        self::assertSame(12, $this->reload($task->getId())->getBacklogPosition());
    }

    public function testTitleChangeIsPersistedAndUpdatedAtChanges(): void
    {
        $task = $this->persistTask();
        $id = $task->getId();
        $createdAt = $task->getCreatedAt();
        $initialUpdatedAt = $task->getUpdatedAt();

        usleep(10_000);

        $task->setTitle('Fix the logout page');
        $this->entityManager->flush();

        $reloaded = $this->reload($id);
        self::assertSame('Fix the logout page', $reloaded->getTitle());
        self::assertEquals($createdAt, $reloaded->getCreatedAt());
        self::assertGreaterThan($initialUpdatedAt, $reloaded->getUpdatedAt());
    }

    public function testAssigneesArePersistedInAssignmentOrder(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');
        $bob = $this->newDeveloper('bob@example.com', 'Bob');
        $carol = $this->newDeveloper('carol@example.com', 'Carol');
        $task = $this->persistTask();

        // Assigned in an order that differs from both the IDs and the names.
        $task->assign($carol);
        $this->entityManager->flush();
        $task->assign($alice);
        $this->entityManager->flush();
        $task->assign($bob);
        $this->entityManager->flush();

        $reloaded = $this->reload($task->getId());

        self::assertSame([$carol->getId(), $alice->getId(), $bob->getId()], self::assigneeIds($reloaded));
        self::assertSame($carol->getId(), $reloaded->getAssignees()[0]->getId());
    }

    public function testAssigneesAddedInOneFlushKeepTheirAssignmentOrder(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');
        $bob = $this->newDeveloper('bob@example.com', 'Bob');
        $carol = $this->newDeveloper('carol@example.com', 'Carol');

        $task = new Task('Fix the login page', $this->project, $this->team, $this->type, $this->creator);
        $task->assign($bob);
        $task->assign($carol);
        $task->assign($alice);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        $reloaded = $this->reload($task->getId());

        self::assertSame([$bob->getId(), $carol->getId(), $alice->getId()], self::assigneeIds($reloaded));
    }

    public function testUnassignIsPersistedAndReassignedDeveloperComesLast(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');
        $bob = $this->newDeveloper('bob@example.com', 'Bob');
        $task = $this->persistTask();
        $task->assign($alice);
        $this->entityManager->flush();
        $task->assign($bob);
        $this->entityManager->flush();
        $id = $task->getId();

        $reloaded = $this->reload($id);
        $reloadedAlice = $this->entityManager->find(Developer::class, $alice->getId());
        $reloaded->unassign($reloadedAlice);
        $this->entityManager->flush();

        self::assertSame([$bob->getId()], self::assigneeIds($this->reload($id)));

        $reloaded = $this->entityManager->find(Task::class, $id);
        $reloadedAlice = $this->entityManager->find(Developer::class, $alice->getId());
        $reloaded->assign($reloadedAlice);
        $this->entityManager->flush();

        self::assertSame([$bob->getId(), $alice->getId()], self::assigneeIds($this->reload($id)));
    }

    public function testAssigningTwiceStoresASingleAssignment(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');
        $task = $this->persistTask();
        $task->assign($alice);
        $this->entityManager->flush();

        $reloaded = $this->reload($task->getId());
        $reloaded->assign($this->entityManager->find(Developer::class, $alice->getId()));
        $this->entityManager->flush();

        self::assertSame([$alice->getId()], self::assigneeIds($this->reload($task->getId())));
        self::assertSame(1, $this->countRows(
            TaskAssignment::class,
            $this->entityManager->getClassMetadata(TaskAssignment::class)->getSingleAssociationJoinColumnName('task'),
            $task->getId(),
        ));
    }

    public function testTheSameDeveloperCannotBeAssignedTwiceAtDatabaseLevel(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');
        $task = $this->persistTask();
        $task->assign($alice);
        $this->entityManager->flush();

        $metadata = $this->entityManager->getClassMetadata(TaskAssignment::class);

        $this->expectException(UniqueConstraintViolationException::class);

        $this->entityManager->getConnection()->insert($metadata->getTableName(), [
            $metadata->getSingleAssociationJoinColumnName('task') => $task->getId(),
            $metadata->getSingleAssociationJoinColumnName('developer') => $alice->getId(),
            $metadata->getColumnName('assignedAt') => '2026-01-01 00:00:00.000000+00',
        ]);
    }

    public function testAssignmentDateIsStoredWithTheProjectDateType(): void
    {
        $metadata = $this->entityManager->getClassMetadata(TaskAssignment::class);

        self::assertSame(UtcDateTimeImmutableMicroType::NAME, $metadata->getTypeOfField('assignedAt'));
        self::assertFalse($metadata->isNullable('assignedAt'));
        self::assertSame(Task::class, $metadata->getAssociationTargetClass('task'));
        self::assertSame(Developer::class, $metadata->getAssociationTargetClass('developer'));
    }

    public function testDeactivatedDeveloperStaysAssigned(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');
        $bob = $this->newDeveloper('bob@example.com', 'Bob');
        $task = $this->persistTask();
        $task->assign($alice);
        $this->entityManager->flush();
        $task->assign($bob);
        $this->entityManager->flush();

        $alice->deactivate();
        $this->entityManager->flush();

        $reloaded = $this->reload($task->getId());
        $reloadedAlice = $this->entityManager->find(Developer::class, $alice->getId());

        self::assertFalse($reloadedAlice->isActive());
        self::assertTrue($reloaded->isAssignedTo($reloadedAlice));
        self::assertSame([$alice->getId(), $bob->getId()], self::assigneeIds($reloaded));
    }

    public function testTasksOfDifferentTeamsCanShareTheSameProject(): void
    {
        $otherTeam = new Team('Platform');
        $this->entityManager->persist($otherTeam);
        $this->entityManager->flush();

        $first = $this->persistTask('Core task');
        $second = $this->persistTask('Platform task', $otherTeam);

        $this->entityManager->clear();
        $reloadedFirst = $this->entityManager->find(Task::class, $first->getId());
        $reloadedSecond = $this->entityManager->find(Task::class, $second->getId());

        self::assertSame($this->project->getId(), $reloadedFirst->getProject()->getId());
        self::assertSame($this->project->getId(), $reloadedSecond->getProject()->getId());
        self::assertSame($this->team->getId(), $reloadedFirst->getTeam()->getId());
        self::assertSame($otherTeam->getId(), $reloadedSecond->getTeam()->getId());
    }

    public function testArchivedTaskIsKeptWithItsArchivingDate(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');
        $task = $this->persistTask();
        $task->assign($alice);
        $task->archive();
        $archivedAt = $task->getArchivedAt();
        $this->entityManager->flush();

        $reloaded = $this->reload($task->getId());

        self::assertTrue($reloaded->isArchived());
        self::assertEquals($archivedAt, $reloaded->getArchivedAt());
        self::assertSame('UTC', $reloaded->getArchivedAt()->getTimezone()->getName());
        self::assertSame('Fix the login page', $reloaded->getTitle());
        self::assertSame([$alice->getId()], self::assigneeIds($reloaded));
    }

    public function testPhysicallyDeletedTaskIsRemovedWithItsAssignmentsButNotTheDevelopers(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');
        $task = $this->persistTask();
        $task->assign($alice);
        $this->entityManager->flush();
        $id = $task->getId();

        $this->entityManager->remove($task);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertNull($this->entityManager->find(Task::class, $id));
        self::assertSame(0, $this->countRows(Task::class, 'id', $id));
        self::assertSame(0, $this->countRows(
            TaskAssignment::class,
            $this->entityManager->getClassMetadata(TaskAssignment::class)->getSingleAssociationJoinColumnName('task'),
            $id,
        ));
        self::assertNotNull($this->entityManager->find(Developer::class, $alice->getId()));
        self::assertNotNull($this->entityManager->find(Project::class, $this->project->getId()));
    }

    public function testDeletingAProjectReferencedByATaskFails(): void
    {
        $this->persistTask();

        $this->expectException(ForeignKeyConstraintViolationException::class);

        $this->entityManager->remove($this->project);
        $this->entityManager->flush();
    }

    public function testDeletingATeamReferencedByATaskFails(): void
    {
        $this->persistTask();

        $this->expectException(ForeignKeyConstraintViolationException::class);

        $this->entityManager->remove($this->team);
        $this->entityManager->flush();
    }

    public function testDeletingATaskTypeReferencedByATaskFails(): void
    {
        $this->persistTask();

        $this->expectException(ForeignKeyConstraintViolationException::class);

        $this->entityManager->remove($this->type);
        $this->entityManager->flush();
    }

    public function testUnreferencedProjectTeamAndTypeCanStillBeDeleted(): void
    {
        $project = new Project('Unused');
        $team = new Team('Unused');
        $type = new TaskType('Task 006 unused type');
        $this->entityManager->persist($project);
        $this->entityManager->persist($team);
        $this->entityManager->persist($type);
        $this->entityManager->flush();
        $ids = [$project->getId(), $team->getId(), $type->getId()];

        $this->persistTask();

        $this->entityManager->remove($project);
        $this->entityManager->remove($team);
        $this->entityManager->remove($type);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertNull($this->entityManager->find(Project::class, $ids[0]));
        self::assertNull($this->entityManager->find(Team::class, $ids[1]));
        self::assertNull($this->entityManager->find(TaskType::class, $ids[2]));
    }

    public function testRepositoryIsTheTaskRepository(): void
    {
        self::assertInstanceOf(TaskRepository::class, $this->entityManager->getRepository(Task::class));
    }

    public function testTaskMapping(): void
    {
        $metadata = $this->entityManager->getClassMetadata(Task::class);

        self::assertSame('task', $metadata->getTableName());

        self::assertFalse($metadata->isNullable('title'));
        self::assertSame(255, $metadata->getFieldMapping('title')->length);

        foreach (['description', 'dod'] as $richField) {
            self::assertSame(Types::JSON, $metadata->getTypeOfField($richField), $richField);
            self::assertTrue($metadata->isNullable($richField), $richField);
        }

        self::assertTrue($metadata->isNullable('storyPoints'));
        self::assertFalse($metadata->isNullable('status'));
        self::assertSame(TaskStatus::class, $metadata->getFieldMapping('status')->enumType);
        self::assertFalse($metadata->isNullable('backlogPosition'));
        self::assertFalse($metadata->isNullable('blocked'));

        foreach (['createdAt', 'updatedAt', 'archivedAt'] as $dateField) {
            self::assertSame(UtcDateTimeImmutableMicroType::NAME, $metadata->getTypeOfField($dateField), $dateField);
        }
        self::assertFalse($metadata->isNullable('createdAt'));
        self::assertFalse($metadata->isNullable('updatedAt'));
        self::assertTrue($metadata->isNullable('archivedAt'));
    }

    public function testProjectTeamTypeAndCreatorAreSingleMandatoryRelations(): void
    {
        $metadata = $this->entityManager->getClassMetadata(Task::class);

        $expected = [
            'project' => Project::class,
            'team' => Team::class,
            'type' => TaskType::class,
            'creator' => Developer::class,
        ];

        foreach ($expected as $association => $target) {
            self::assertTrue($metadata->isSingleValuedAssociation($association), $association);
            self::assertSame($target, $metadata->getAssociationTargetClass($association), $association);

            $joinColumns = $metadata->getAssociationMapping($association)->joinColumns;
            self::assertCount(1, $joinColumns, $association);
            self::assertFalse($joinColumns[0]->nullable, sprintf('%s must be a non-nullable foreign key.', $association));
        }
    }
}
