<?php

namespace App\Tests\Integration\Blockage;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Domain\Task\TaskStatus;
use App\Entity\Blockage;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class BlockagePersistenceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Project $project;
    private Team $team;
    private TaskType $type;
    private Developer $creator;
    private Developer $alice;
    private Developer $bob;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $this->project = new Project('Kanbai');
        $this->team = new Team('Core');
        $this->type = new TaskType('Task 010 test type');
        $this->entityManager->persist($this->project);
        $this->entityManager->persist($this->team);
        $this->entityManager->persist($this->type);
        $this->creator = $this->newDeveloper('creator@example.com', 'Creator');
        $this->alice = $this->newDeveloper('alice@example.com', 'Alice');
        $this->bob = $this->newDeveloper('bob@example.com', 'Bob');
    }

    private function newDeveloper(string $email, string $name): Developer
    {
        $developer = new Developer($email, $name);
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    private function persistTask(): Task
    {
        $task = new Task('Fix the login page', $this->project, $this->team, $this->type, $this->creator);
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

    private function developer(Developer $developer): Developer
    {
        $managed = $this->entityManager->find(Developer::class, $developer->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function countBlockages(int $taskId): int
    {
        $metadata = $this->entityManager->getClassMetadata(Blockage::class);

        return (int) $this->entityManager->getConnection()->fetchOne(
            sprintf('SELECT COUNT(*) FROM %s WHERE %s = ?', $metadata->getTableName(), $metadata->getSingleAssociationJoinColumnName('task')),
            [$taskId],
        );
    }

    public function testActiveBlockageIsPersistedWithTheTaskAndIdentifiableAfterReload(): void
    {
        $task = $this->persistTask();
        $blockage = $task->block($this->alice, 'Waiting for the API key');
        $blockedAt = $blockage->getBlockedAt();
        $this->entityManager->flush();

        self::assertIsInt($blockage->getId());

        $reloaded = $this->reload($task->getId());

        self::assertTrue($reloaded->isBlocked());
        self::assertSame(TaskStatus::ToDo, $reloaded->getStatus());
        $current = $reloaded->getCurrentBlockage();
        self::assertNotNull($current);
        self::assertSame($blockage->getId(), $current->getId());
        self::assertTrue($current->isActive());
        self::assertSame($reloaded, $current->getTask());
        self::assertSame($this->alice->getId(), $current->getBlockedBy()->getId());
        self::assertSame('Waiting for the API key', $current->getComment());
        self::assertEquals($blockedAt, $current->getBlockedAt());
        self::assertSame('UTC', $current->getBlockedAt()->getTimezone()->getName());
        self::assertNull($current->getUnblockedBy());
        self::assertNull($current->getUnblockedAt());
        self::assertCount(1, $reloaded->getBlockages());
    }

    public function testUnblockingAReloadedTaskIsPersisted(): void
    {
        $task = $this->persistTask();
        $task->block($this->alice, 'Waiting for the API key');
        $this->entityManager->flush();
        $id = $task->getId();

        $reloaded = $this->reload($id);
        $closed = $reloaded->unblock($this->developer($this->bob));
        $unblockedAt = $closed->getUnblockedAt();
        $this->entityManager->flush();

        $again = $this->reload($id);

        self::assertFalse($again->isBlocked());
        self::assertNull($again->getCurrentBlockage());
        $blockages = $again->getBlockages();
        self::assertCount(1, $blockages);
        self::assertSame($closed->getId(), $blockages[0]->getId());
        self::assertFalse($blockages[0]->isActive());
        self::assertSame($this->alice->getId(), $blockages[0]->getBlockedBy()->getId());
        self::assertSame($this->bob->getId(), $blockages[0]->getUnblockedBy()?->getId());
        self::assertEquals($unblockedAt, $blockages[0]->getUnblockedAt());
        self::assertSame('UTC', $blockages[0]->getUnblockedAt()?->getTimezone()->getName());
        self::assertSame('Waiting for the API key', $blockages[0]->getComment());
        self::assertSame(TaskStatus::ToDo, $again->getStatus());
    }

    public function testAllCyclesAreKeptInChronologicalOrderAndTheCurrentOneIsIdentifiable(): void
    {
        $task = $this->persistTask();
        $id = $task->getId();

        // Each step is flushed and reloaded: the history must survive across requests.
        $first = $task->block($this->alice, 'Waiting for the API key');
        $this->entityManager->flush();
        $firstId = $first->getId();
        $firstBlockedAt = $first->getBlockedAt();

        $this->reload($id)->unblock($this->developer($this->bob));
        $this->entityManager->flush();

        $second = $this->reload($id)->block($this->developer($this->bob), 'Production incident');
        $this->entityManager->flush();
        $secondId = $second->getId();

        $this->reload($id)->unblock($this->developer($this->alice));
        $this->entityManager->flush();

        $third = $this->reload($id)->block($this->developer($this->alice), 'Blocked again');
        $this->entityManager->flush();
        $thirdId = $third->getId();

        $reloaded = $this->reload($id);
        $blockages = $reloaded->getBlockages();

        self::assertSame(3, $this->countBlockages($id));
        self::assertSame([$firstId, $secondId, $thirdId], array_map(static fn (Blockage $blockage): ?int => $blockage->getId(), $blockages));
        self::assertTrue($reloaded->isBlocked());
        self::assertSame($thirdId, $reloaded->getCurrentBlockage()?->getId());

        [$firstReloaded, $secondReloaded, $thirdReloaded] = $blockages;

        self::assertEquals($firstBlockedAt, $firstReloaded->getBlockedAt());
        self::assertSame('Waiting for the API key', $firstReloaded->getComment());
        self::assertSame($this->alice->getId(), $firstReloaded->getBlockedBy()->getId());
        self::assertSame($this->bob->getId(), $firstReloaded->getUnblockedBy()?->getId());
        self::assertFalse($firstReloaded->isActive());

        self::assertSame('Production incident', $secondReloaded->getComment());
        self::assertSame($this->bob->getId(), $secondReloaded->getBlockedBy()->getId());
        self::assertSame($this->alice->getId(), $secondReloaded->getUnblockedBy()?->getId());
        self::assertFalse($secondReloaded->isActive());

        self::assertSame('Blocked again', $thirdReloaded->getComment());
        self::assertTrue($thirdReloaded->isActive());
        self::assertNull($thirdReloaded->getUnblockedBy());

        self::assertGreaterThan($firstReloaded->getBlockedAt(), $firstReloaded->getUnblockedAt());
        self::assertGreaterThan($firstReloaded->getUnblockedAt(), $secondReloaded->getBlockedAt());
        self::assertGreaterThan($secondReloaded->getBlockedAt(), $secondReloaded->getUnblockedAt());
        self::assertGreaterThan($secondReloaded->getUnblockedAt(), $thirdReloaded->getBlockedAt());
    }

    public function testCyclesCreatedInOneFlushKeepTheirChronologicalOrder(): void
    {
        $task = new Task('Fix the login page', $this->project, $this->team, $this->type, $this->creator);
        $first = $task->block($this->alice, 'First reason');
        $task->unblock($this->alice);
        $second = $task->block($this->bob, 'Second reason');
        $task->unblock($this->bob);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        $reloaded = $this->reload($task->getId());

        self::assertFalse($reloaded->isBlocked());
        self::assertNull($reloaded->getCurrentBlockage());
        self::assertSame(
            [$first->getId(), $second->getId()],
            array_map(static fn (Blockage $blockage): ?int => $blockage->getId(), $reloaded->getBlockages()),
        );
        self::assertSame(['First reason', 'Second reason'], array_map(static fn (Blockage $blockage): string => $blockage->getComment(), $reloaded->getBlockages()));
    }

    public function testAtMostOneActiveBlockagePerTaskAtDatabaseLevel(): void
    {
        $task = $this->persistTask();
        $task->block($this->alice, 'Waiting for the API key');
        $this->entityManager->flush();

        $metadata = $this->entityManager->getClassMetadata(Blockage::class);

        $this->expectException(UniqueConstraintViolationException::class);

        $this->entityManager->getConnection()->insert($metadata->getTableName(), [
            $metadata->getSingleAssociationJoinColumnName('task') => $task->getId(),
            $metadata->getSingleAssociationJoinColumnName('blockedBy') => $this->bob->getId(),
            $metadata->getColumnName('comment') => 'Second active blockage',
            $metadata->getColumnName('blockedAt') => '2026-01-01 00:00:00.000000+00',
        ]);
    }

    public function testSeveralClosedBlockagesAndOneActiveAreAllowedAtDatabaseLevel(): void
    {
        $task = $this->persistTask();
        $task->block($this->alice, 'Waiting for the API key');
        $this->entityManager->flush();

        $metadata = $this->entityManager->getClassMetadata(Blockage::class);
        $connection = $this->entityManager->getConnection();
        foreach (['2025-01-01', '2025-02-01'] as $day) {
            $connection->insert($metadata->getTableName(), [
                $metadata->getSingleAssociationJoinColumnName('task') => $task->getId(),
                $metadata->getSingleAssociationJoinColumnName('blockedBy') => $this->bob->getId(),
                $metadata->getColumnName('comment') => 'Closed blockage',
                $metadata->getColumnName('blockedAt') => $day.' 08:00:00.000000+00',
                $metadata->getSingleAssociationJoinColumnName('unblockedBy') => $this->alice->getId(),
                $metadata->getColumnName('unblockedAt') => $day.' 09:00:00.000000+00',
            ]);
        }

        self::assertSame(3, $this->countBlockages($task->getId()));
    }

    public function testDeletingATaskDeletesItsBlockagesButNotTheDevelopers(): void
    {
        $task = $this->persistTask();
        $task->block($this->alice, 'Waiting for the API key');
        $task->unblock($this->bob);
        $task->block($this->bob, 'Production incident');
        $this->entityManager->flush();
        $id = $task->getId();

        $this->entityManager->remove($task);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertNull($this->entityManager->find(Task::class, $id));
        self::assertSame(0, $this->countBlockages($id));
        self::assertNotNull($this->entityManager->find(Developer::class, $this->alice->getId()));
        self::assertNotNull($this->entityManager->find(Developer::class, $this->bob->getId()));
    }

    public function testDeletingTheTaskRowCascadesToItsBlockagesAtDatabaseLevel(): void
    {
        $task = $this->persistTask();
        $task->block($this->alice, 'Waiting for the API key');
        $this->entityManager->flush();
        $id = $task->getId();

        $this->entityManager->getConnection()->delete($this->entityManager->getClassMetadata(Task::class)->getTableName(), ['id' => $id]);

        self::assertSame(0, $this->countBlockages($id));
    }

    public function testDeletingADeveloperWhoBlockedATaskFails(): void
    {
        $task = $this->persistTask();
        $task->block($this->alice, 'Waiting for the API key');
        $this->entityManager->flush();

        $this->expectException(ForeignKeyConstraintViolationException::class);

        $this->entityManager->getConnection()->delete(
            $this->entityManager->getClassMetadata(Developer::class)->getTableName(),
            ['id' => $this->alice->getId()],
        );
    }

    public function testDeletingADeveloperWhoUnblockedATaskFails(): void
    {
        $task = $this->persistTask();
        $task->block($this->alice, 'Waiting for the API key');
        $task->unblock($this->bob);
        $this->entityManager->flush();

        $this->expectException(ForeignKeyConstraintViolationException::class);

        $this->entityManager->getConnection()->delete(
            $this->entityManager->getClassMetadata(Developer::class)->getTableName(),
            ['id' => $this->bob->getId()],
        );
    }

    public function testBlockageMapping(): void
    {
        $metadata = $this->entityManager->getClassMetadata(Blockage::class);

        self::assertSame(Types::TEXT, $metadata->getTypeOfField('comment'));
        self::assertFalse($metadata->isNullable('comment'));

        self::assertSame(UtcDateTimeImmutableMicroType::NAME, $metadata->getTypeOfField('blockedAt'));
        self::assertFalse($metadata->isNullable('blockedAt'));
        self::assertSame(UtcDateTimeImmutableMicroType::NAME, $metadata->getTypeOfField('unblockedAt'));
        self::assertTrue($metadata->isNullable('unblockedAt'));

        $expected = [
            'task' => [Task::class, false],
            'blockedBy' => [Developer::class, false],
            'unblockedBy' => [Developer::class, true],
        ];
        foreach ($expected as $association => [$target, $nullable]) {
            self::assertTrue($metadata->isSingleValuedAssociation($association), $association);
            self::assertSame($target, $metadata->getAssociationTargetClass($association), $association);
            $joinColumns = $metadata->getAssociationMapping($association)->joinColumns;
            self::assertCount(1, $joinColumns, $association);
            self::assertSame($nullable, $joinColumns[0]->nullable ?? true, $association);
        }
    }

    public function testBlankCommentIsAValidationViolation(): void
    {
        $task = new Task('Fix the login page', $this->project, $this->team, $this->type, $this->creator);
        $blockage = $task->block($this->alice, 'Waiting for the API key');
        $validator = self::getContainer()->get(ValidatorInterface::class);

        self::assertCount(0, $validator->validate($blockage));

        // Bypass the domain guard to check the Validator constraint itself (NotBlank after trim).
        new \ReflectionProperty(Blockage::class, 'comment')->setValue($blockage, "  \n ");
        $violations = $validator->validate($blockage);

        self::assertCount(1, $violations);
        self::assertSame('comment', $violations[0]->getPropertyPath());
    }
}
