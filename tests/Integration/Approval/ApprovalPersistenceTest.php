<?php

namespace App\Tests\Integration\Approval;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Domain\Task\Exception\CreatorCannotApproveException;
use App\Entity\Approval;
use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ApprovalPersistenceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Developer $creator;
    private Task $task;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $this->creator = $this->newDeveloper('creator@example.com', 'Creator');
        $this->task = $this->newTask('Fix the login page');
    }

    private function newDeveloper(string $email, string $name): Developer
    {
        $developer = new Developer($email, $name);
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    private function newTask(string $title): Task
    {
        $project = new Project('Kanbai '.$title);
        $team = new Team('Core '.$title);
        $type = new TaskType('Task 009 type '.$title);
        $this->entityManager->persist($project);
        $this->entityManager->persist($team);
        $this->entityManager->persist($type);
        $task = new Task($title, $project, $team, $type, $this->creator);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return $task;
    }

    private function reloadTask(int $id): Task
    {
        $this->entityManager->clear();
        $task = $this->entityManager->find(Task::class, $id);
        self::assertNotNull($task);

        return $task;
    }

    private function developer(Developer $developer): Developer
    {
        $found = $this->entityManager->find(Developer::class, $developer->getId());
        self::assertNotNull($found);

        return $found;
    }

    /**
     * @return list<int|null>
     */
    private static function approverIds(Task $task): array
    {
        return array_map(static fn (Developer $developer): ?int => $developer->getId(), $task->getApprovers());
    }

    private function countApprovalRows(int $taskId): int
    {
        $metadata = $this->entityManager->getClassMetadata(Approval::class);

        return (int) $this->entityManager->getConnection()->fetchOne(
            sprintf('SELECT COUNT(*) FROM %s WHERE %s = ?', $metadata->getTableName(), $metadata->getSingleAssociationJoinColumnName('task')),
            [$taskId],
        );
    }

    private function countCommentRows(int $taskId): int
    {
        $metadata = $this->entityManager->getClassMetadata(Comment::class);

        return (int) $this->entityManager->getConnection()->fetchOne(
            sprintf('SELECT COUNT(*) FROM %s WHERE %s = ?', $metadata->getTableName(), $metadata->getSingleAssociationJoinColumnName('task')),
            [$taskId],
        );
    }

    public function testApprovalsArePersistedInApprovalOrder(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');
        $bob = $this->newDeveloper('bob@example.com', 'Bob');
        $carol = $this->newDeveloper('carol@example.com', 'Carol');

        // Approved in an order that differs from both the IDs and the names.
        $this->task->approve($carol);
        $this->entityManager->flush();
        $this->task->approve($alice);
        $this->entityManager->flush();
        $this->task->approve($bob);
        $this->entityManager->flush();

        $reloaded = $this->reloadTask($this->task->getId());

        self::assertSame([$carol->getId(), $alice->getId(), $bob->getId()], self::approverIds($reloaded));
        self::assertSame(3, $reloaded->countApprovals());
        self::assertTrue($reloaded->hasApprovalFrom($this->developer($alice)));
        self::assertFalse($reloaded->hasApprovalFrom($this->developer($this->creator)));
    }

    public function testApprovalsAddedInOneFlushKeepTheirApprovalOrder(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');
        $bob = $this->newDeveloper('bob@example.com', 'Bob');
        $carol = $this->newDeveloper('carol@example.com', 'Carol');

        $this->task->approve($bob);
        $this->task->approve($carol);
        $this->task->approve($alice);
        $this->entityManager->flush();

        $reloaded = $this->reloadTask($this->task->getId());

        self::assertSame([$bob->getId(), $carol->getId(), $alice->getId()], self::approverIds($reloaded));
    }

    public function testApprovalDateIsSetWhenApprovingAndStoredInUtc(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');

        $before = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->task->approve($alice);
        $after = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->entityManager->flush();
        $this->entityManager->clear();

        $approvals = $this->entityManager->getRepository(Approval::class)->findBy(['task' => $this->task->getId()]);

        self::assertCount(1, $approvals);
        $approval = $approvals[0];
        self::assertIsInt($approval->getId());
        self::assertSame($this->task->getId(), $approval->getTask()->getId());
        self::assertSame($alice->getId(), $approval->getDeveloper()->getId());
        self::assertSame('UTC', $approval->getApprovedAt()->getTimezone()->getName());
        self::assertGreaterThanOrEqual($before, $approval->getApprovedAt());
        self::assertLessThanOrEqual($after, $approval->getApprovedAt());
    }

    public function testApprovingTwiceStoresASingleApproval(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');
        $this->task->approve($alice);
        $this->entityManager->flush();

        $reloaded = $this->reloadTask($this->task->getId());
        $reloaded->approve($this->developer($alice));
        $this->entityManager->flush();

        $again = $this->reloadTask($this->task->getId());
        self::assertSame([$alice->getId()], self::approverIds($again));
        self::assertSame(1, $again->countApprovals());
        self::assertSame(1, $this->countApprovalRows($this->task->getId()));
    }

    public function testTheSameDeveloperCannotApproveTwiceAtDatabaseLevel(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');
        $this->task->approve($alice);
        $this->entityManager->flush();

        $metadata = $this->entityManager->getClassMetadata(Approval::class);

        $this->expectException(UniqueConstraintViolationException::class);

        $this->entityManager->getConnection()->insert($metadata->getTableName(), [
            $metadata->getSingleAssociationJoinColumnName('task') => $this->task->getId(),
            $metadata->getSingleAssociationJoinColumnName('developer') => $alice->getId(),
            $metadata->getColumnName('approvedAt') => '2026-01-01 00:00:00.000000+00',
        ]);
    }

    public function testTheSameDeveloperCanApproveSeveralTasks(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');
        $otherTask = $this->newTask('Fix the logout page');

        $this->task->approve($alice);
        $otherTask->approve($alice);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame([$alice->getId()], self::approverIds($this->entityManager->find(Task::class, $this->task->getId())));
        self::assertSame([$alice->getId()], self::approverIds($this->entityManager->find(Task::class, $otherTask->getId())));
    }

    public function testCreatorCannotApproveTheirOwnTaskAfterReload(): void
    {
        $reloaded = $this->reloadTask($this->task->getId());

        try {
            $reloaded->approve($this->developer($this->creator));
            self::fail('The creator must not be able to approve their own task.');
        } catch (CreatorCannotApproveException) {
        }
        $this->entityManager->flush();

        self::assertSame(0, $this->countApprovalRows($this->task->getId()));
        self::assertSame([], self::approverIds($this->reloadTask($this->task->getId())));
    }

    public function testWithdrawalIsPersistedAndOnlyRemovesThatDevelopersApproval(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');
        $bob = $this->newDeveloper('bob@example.com', 'Bob');
        $this->task->approve($alice);
        $this->entityManager->flush();
        $this->task->approve($bob);
        $this->entityManager->flush();
        $id = $this->task->getId();

        $reloaded = $this->reloadTask($id);
        $reloaded->withdrawApproval($this->developer($alice));
        $this->entityManager->flush();

        $again = $this->reloadTask($id);
        self::assertSame([$bob->getId()], self::approverIds($again));
        self::assertFalse($again->hasApprovalFrom($this->developer($alice)));
        self::assertSame(1, $again->countApprovals());
        self::assertSame(1, $this->countApprovalRows($id));
    }

    public function testDeveloperCanApproveAgainAfterWithdrawing(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');
        $bob = $this->newDeveloper('bob@example.com', 'Bob');
        $this->task->approve($alice);
        $this->entityManager->flush();
        $this->task->approve($bob);
        $this->entityManager->flush();
        $id = $this->task->getId();

        $reloaded = $this->reloadTask($id);
        $reloaded->withdrawApproval($this->developer($alice));
        $this->entityManager->flush();

        $reloaded = $this->reloadTask($id);
        $reloaded->approve($this->developer($alice));
        $this->entityManager->flush();

        self::assertSame([$bob->getId(), $alice->getId()], self::approverIds($this->reloadTask($id)));
        self::assertSame(2, $this->countApprovalRows($id));
    }

    public function testDeactivatedDeveloperKeepsTheirApprovalAndItIsStillCounted(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');
        $bob = $this->newDeveloper('bob@example.com', 'Bob');
        $this->task->approve($alice);
        $this->entityManager->flush();
        $this->task->approve($bob);
        $this->entityManager->flush();

        $alice->deactivate();
        $this->entityManager->flush();

        $reloaded = $this->reloadTask($this->task->getId());
        $reloadedAlice = $this->developer($alice);

        self::assertFalse($reloadedAlice->isActive());
        self::assertTrue($reloaded->hasApprovalFrom($reloadedAlice));
        self::assertSame([$alice->getId(), $bob->getId()], self::approverIds($reloaded));
        self::assertSame(2, $reloaded->countApprovals());
        self::assertSame(2, $this->countApprovalRows($this->task->getId()));
    }

    public function testApprovingCreatesNoComment(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');

        $this->task->approve($alice);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(0, $this->countCommentRows($this->task->getId()));
    }

    public function testCommentsDoNotChangeApprovals(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');
        $bob = $this->newDeveloper('bob@example.com', 'Bob');
        $this->task->approve($alice);
        $this->entityManager->flush();

        $content = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'LGTM']]]]];
        $this->entityManager->persist(new Comment($this->task, $bob, $content));
        $this->entityManager->persist(new Comment($this->task, $alice, $content));
        $this->entityManager->flush();

        $reloaded = $this->reloadTask($this->task->getId());

        self::assertSame(2, $this->countCommentRows($this->task->getId()));
        self::assertSame([$alice->getId()], self::approverIds($reloaded));
        self::assertFalse($reloaded->hasApprovalFrom($this->developer($bob)));
        self::assertSame(1, $reloaded->countApprovals());
    }

    public function testPhysicallyDeletedTaskIsRemovedWithItsApprovalsButNotTheDevelopers(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');
        $this->task->approve($alice);
        $this->entityManager->flush();
        $id = $this->task->getId();

        $this->entityManager->remove($this->task);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertNull($this->entityManager->find(Task::class, $id));
        self::assertSame(0, $this->countApprovalRows($id));
        self::assertNotNull($this->entityManager->find(Developer::class, $alice->getId()));
    }

    public function testDeletingADeveloperWithAnApprovalFails(): void
    {
        $alice = $this->newDeveloper('alice@example.com', 'Alice');
        $this->task->approve($alice);
        $this->entityManager->flush();

        $this->expectException(ForeignKeyConstraintViolationException::class);

        $this->entityManager->remove($alice);
        $this->entityManager->flush();
    }

    public function testApprovalMapping(): void
    {
        $metadata = $this->entityManager->getClassMetadata(Approval::class);

        self::assertSame(UtcDateTimeImmutableMicroType::NAME, $metadata->getTypeOfField('approvedAt'));
        self::assertFalse($metadata->isNullable('approvedAt'));

        foreach (['task' => Task::class, 'developer' => Developer::class] as $association => $target) {
            self::assertTrue($metadata->isSingleValuedAssociation($association), $association);
            self::assertSame($target, $metadata->getAssociationTargetClass($association), $association);

            $joinColumns = $metadata->getAssociationMapping($association)->joinColumns;
            self::assertCount(1, $joinColumns, $association);
            self::assertFalse($joinColumns[0]->nullable, sprintf('%s must be a non-nullable foreign key.', $association));
        }
    }
}
