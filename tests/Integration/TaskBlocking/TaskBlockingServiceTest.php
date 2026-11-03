<?php

namespace App\Tests\Integration\TaskBlocking;

use App\Domain\Task\Exception\BlockCommentRequiredException;
use App\Domain\Task\Exception\DoneTaskCannotBeBlockedException;
use App\Domain\Task\Exception\TaskAlreadyBlockedException;
use App\Domain\Task\Exception\TaskNotInActiveSprintException;
use App\Domain\Task\TaskStatus;
use App\Entity\Blockage;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Task\ReadyForWork;
use App\Service\Task\TaskBlocking;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 041: the blocking use case (App\Service\Task\TaskBlocking), called as the controller does.
 *
 * Contract:
 * - TaskBlocking::block(Task $task, Developer $developer, string $comment): Blockage
 *   Opens a blocking cycle (Task::block()) and flushes it. Allowed only when:
 *     - the comment is not blank -> BlockCommentRequiredException (App\Domain\Task\Exception),
 *     - the task is not Done -> DoneTaskCannotBeBlockedException,
 *     - the task takes part in an active sprint (a Sprint not closed, through a SprintOccurrence)
 *       -> TaskNotInActiveSprintException,
 *     - the task is not already blocked -> TaskAlreadyBlockedException.
 *   A refusal records nothing. The status is never changed.
 * - Every block event is kept: closed cycles are never altered, a new cycle is appended.
 * - A blocked task is never ready for work (App\Service\Task\ReadyForWork::isReady() and
 *   evaluateMany()), whatever its approvals.
 *
 * Fetched with static::getContainer()->get(TaskBlocking::class).
 */
final class TaskBlockingServiceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private TaskBlocking $blocking;
    private ReadyForWork $readyForWork;
    private Developer $creator;
    private Developer $alice;
    private Developer $bob;
    private Team $team;
    private TaskType $type;
    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->blocking = self::getContainer()->get(TaskBlocking::class);
        $this->readyForWork = self::getContainer()->get(ReadyForWork::class);

        $this->project = new Project('Blocking service');
        $this->team = new Team('Blocking core');
        $this->type = new TaskType('Blocking type');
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

    /**
     * @param 'active'|'closed'|'none' $sprint
     */
    private function persistTask(TaskStatus $status = TaskStatus::ToDo, string $sprint = 'active', int $requiredApprovals = 0): Task
    {
        $task = new Task('Block me', $this->project, $this->team, $this->type, $this->creator);
        $association = new TeamTaskType($this->team, $this->type);
        $association->changeRequiredApprovals($requiredApprovals);
        $this->entityManager->persist($association);
        $this->entityManager->persist($task);

        if ('none' !== $sprint) {
            $entity = new Sprint($this->team, 1, 'Sprint 1');
            if ('closed' === $sprint) {
                $entity->close();
            }
            $this->entityManager->persist($entity);
            $this->entityManager->persist(SprintOccurrence::planned($entity, $task, null));
        }
        $this->entityManager->flush();

        if (TaskStatus::ToDo !== $status) {
            $this->entityManager->getConnection()->executeStatement('UPDATE task SET status = ? WHERE id = ?', [$status->value, $task->getId()]);
        }
        $this->entityManager->clear();

        return $this->entityManager->find(Task::class, $task->getId());
    }

    private function reload(Task $task): Task
    {
        $id = $task->getId();
        $this->entityManager->clear();

        return $this->entityManager->find(Task::class, $id);
    }

    private function countBlockages(Task $task): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM blockage WHERE task_id = ?', [$task->getId()]);
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    // ---------------------------------------------------------------- success

    /**
     * @return iterable<string, array{TaskStatus}>
     */
    public static function blockableStatuses(): iterable
    {
        yield 'To do' => [TaskStatus::ToDo];
        yield 'In progress' => [TaskStatus::InProgress];
    }

    #[DataProvider('blockableStatuses')]
    public function testATaskOfAnActiveSprintIsBlockedWithCommentAuthorAndDate(TaskStatus $status): void
    {
        $task = $this->persistTask($status);
        $before = new \DateTimeImmutable();

        $blockage = $this->blocking->block($task, $this->alice, 'Waiting for the API key');

        $after = new \DateTimeImmutable();
        self::assertInstanceOf(Blockage::class, $blockage);
        self::assertTrue($blockage->isActive());
        self::assertSame('Waiting for the API key', $blockage->getComment());
        self::assertSame($this->alice, $blockage->getBlockedBy());
        self::assertGreaterThanOrEqual($before, $blockage->getBlockedAt());
        self::assertLessThanOrEqual($after, $blockage->getBlockedAt());

        $reloaded = $this->reload($task);
        self::assertTrue($reloaded->isBlocked());
        self::assertSame($status, $reloaded->getStatus(), 'Blocking never changes the status.');
        self::assertSame(1, $this->countBlockages($task));
    }

    public function testTheBlockageIsPersistedInTheHistoryAndIdentifiableAfterReload(): void
    {
        $task = $this->persistTask(TaskStatus::InProgress);

        $this->blocking->block($task, $this->bob, 'Production incident');

        $current = $this->reload($task)->getCurrentBlockage();
        self::assertNotNull($current);
        self::assertSame('Production incident', $current->getComment());
        self::assertSame($this->bob->getId(), $current->getBlockedBy()->getId());
        self::assertNull($current->getUnblockedAt());
    }

    public function testEveryBlockEventIsKeptAndTheNewCycleIsAppended(): void
    {
        $task = $this->persistTask();
        // Earlier closed cycle, written as the history keeps it.
        $first = new Blockage($task, $this->alice, 'Waiting for design', new \DateTimeImmutable('2026-10-01 09:00:00 UTC'));
        $first->close($this->bob, new \DateTimeImmutable('2026-10-02 10:00:00 UTC'));
        $this->entityManager->persist($first);
        $this->entityManager->flush();
        $task = $this->reload($task);

        $second = $this->blocking->block($task, $this->bob, 'Production incident');

        self::assertSame(2, $this->countBlockages($task));
        $task = $this->reload($task);
        $history = $task->getBlockages();
        self::assertCount(2, $history);
        self::assertSame('Waiting for design', $history[0]->getComment());
        self::assertSame($this->alice->getId(), $history[0]->getBlockedBy()->getId());
        self::assertSame($this->bob->getId(), $history[0]->getUnblockedBy()?->getId());
        self::assertFalse($history[0]->isActive());
        self::assertSame('Production incident', $history[1]->getComment());
        self::assertSame($this->bob->getId(), $history[1]->getBlockedBy()->getId());
        self::assertTrue($history[1]->isActive());
        self::assertSame($task->getCurrentBlockage()?->getId(), $history[1]->getId());
        self::assertSame('Production incident', $second->getComment());
    }

    // ---------------------------------------------------------------- refusals

    public function testADoneTaskCannotBeBlocked(): void
    {
        $task = $this->persistTask(TaskStatus::Done);

        try {
            $this->blocking->block($task, $this->alice, 'Waiting for the API key');
            self::fail('A Done task must not be blockable.');
        } catch (DoneTaskCannotBeBlockedException $exception) {
            self::assertInstanceOf(\DomainException::class, $exception);
        }

        self::assertSame(0, $this->countBlockages($task));
        $reloaded = $this->reload($task);
        self::assertFalse($reloaded->isBlocked());
        self::assertSame(TaskStatus::Done, $reloaded->getStatus());
    }

    /**
     * @return iterable<string, array{'none'|'closed'}>
     */
    public static function sprintsWithoutAnActiveOne(): iterable
    {
        yield 'never in a sprint' => ['none'];
        yield 'only in a closed sprint' => ['closed'];
    }

    #[DataProvider('sprintsWithoutAnActiveOne')]
    public function testATaskOutsideAnActiveSprintCannotBeBlocked(string $sprint): void
    {
        $task = $this->persistTask(TaskStatus::ToDo, $sprint);

        try {
            $this->blocking->block($task, $this->alice, 'Waiting for the API key');
            self::fail('Only a task in an active sprint may be blocked.');
        } catch (TaskNotInActiveSprintException $exception) {
            self::assertInstanceOf(\DomainException::class, $exception);
        }

        self::assertSame(0, $this->countBlockages($task));
        self::assertFalse($this->reload($task)->isBlocked());
    }

    public function testAnAlreadyBlockedTaskIsRefusedAndKeepsItsCurrentBlockage(): void
    {
        $task = $this->persistTask();
        $this->blocking->block($task, $this->alice, 'Waiting for the API key');

        try {
            $this->blocking->block($this->reload($task), $this->bob, 'Another reason');
            self::fail('A task has at most one active blockage.');
        } catch (TaskAlreadyBlockedException $exception) {
            self::assertInstanceOf(\DomainException::class, $exception);
        }

        self::assertSame(1, $this->countBlockages($task));
        $current = $this->reload($task)->getCurrentBlockage();
        self::assertNotNull($current);
        self::assertSame('Waiting for the API key', $current->getComment());
        self::assertSame($this->alice->getId(), $current->getBlockedBy()->getId());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blankComments(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces' => ['   '];
        yield 'whitespace characters' => [" \n\t\r "];
    }

    #[DataProvider('blankComments')]
    public function testABlankCommentIsRefused(string $comment): void
    {
        $task = $this->persistTask();

        try {
            $this->blocking->block($task, $this->alice, $comment);
            self::fail('The blocking comment is mandatory.');
        } catch (BlockCommentRequiredException $exception) {
            self::assertInstanceOf(\DomainException::class, $exception);
        }

        self::assertSame(0, $this->countBlockages($task));
        self::assertFalse($this->reload($task)->isBlocked());
    }

    // ---------------------------------------------------------------- ready for work

    public function testABlockedTaskIsNeverReadyForWork(): void
    {
        $task = $this->persistTask(TaskStatus::InProgress, 'active', 0);
        self::assertTrue($this->readyForWork->isReady($task), 'Precondition: ready when not blocked.');

        $this->blocking->block($task, $this->alice, 'Waiting for the API key');

        $blocked = $this->reload($task);
        self::assertFalse($this->readyForWork->isReady($blocked));
        self::assertSame([$blocked->getId() => false], $this->readyForWork->evaluateMany([$blocked]));
    }

    public function testABlockedTaskWithEnoughApprovalsIsNotReadyForWork(): void
    {
        $task = $this->persistTask(TaskStatus::ToDo, 'active', 1);
        $task = $this->reload($task);
        $task->approve($this->reloadDeveloper($this->bob));
        $this->entityManager->flush();
        $task = $this->reload($task);
        self::assertTrue($this->readyForWork->isReady($task), 'Precondition: enough approvals.');

        $this->blocking->block($task, $this->alice, 'Waiting for the API key');

        $blocked = $this->reload($task);
        self::assertSame(1, $blocked->countApprovals());
        self::assertFalse($this->readyForWork->isReady($blocked));
        self::assertSame([$blocked->getId() => false], $this->readyForWork->evaluateMany([$blocked]));
    }

    private function reloadDeveloper(Developer $developer): Developer
    {
        $id = $developer->getId();
        $this->entityManager->clear();

        return $this->entityManager->find(Developer::class, $id);
    }
}
