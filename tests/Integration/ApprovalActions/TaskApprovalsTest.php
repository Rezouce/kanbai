<?php

namespace App\Tests\Integration\ApprovalActions;

use App\Domain\Task\Exception\ArchivedTaskException;
use App\Domain\Task\Exception\CreatorCannotApproveException;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Task\ReadyForWork;
use App\Service\Task\TaskApprovals;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 038: approval actions through the use case.
 *
 * Contract:
 * - App\Service\Task\TaskApprovals (autowired service), every operation flushes:
 *   - approve(Task $task, Developer $actor): void
 *     the actor approves the task (himself only); idempotent (already approved: the original
 *     approval is kept, no duplicate row).
 *     @throws App\Domain\Task\Exception\CreatorCannotApproveException when the actor is the
 *             task creator (nothing recorded)
 *     @throws App\Domain\Task\Exception\ArchivedTaskException (new, \DomainException, HTTP 409)
 *             when the task is archived (nothing recorded)
 *   - withdraw(Task $task, Developer $actor): void
 *     withdraws the actor's OWN approval (the others are untouched); no-op when the actor has
 *     not approved.
 *     @throws App\Domain\Task\Exception\ArchivedTaskException when the task is archived
 *             (approvals unchanged)
 *   There is deliberately no operation approving or withdrawing on behalf of someone else.
 * - Ready for work (App\Service\Task\ReadyForWork) reflects the change right after the call.
 * - Allowed on blocked tasks and on tasks in an active sprint.
 * - Approving creates no comment.
 * - Concurrency: like App\Service\Task\TaskAssignments, the service locks the task row and works
 *   on the approvals as committed under that lock, whatever the caller already loaded (an
 *   approval committed by a concurrent request after the task was read is neither lost nor
 *   duplicated, and the given Task reflects it after the call). Simulated with a task whose
 *   approvals were loaded before a row was inserted behind the ORM's back.
 *   Developers given detached (loaded before an EntityManager::clear()) are resolved to their
 *   managed instance, as in TaskAssignments (Task compares developers by identity).
 */
final class TaskApprovalsTest extends KernelTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private string $suffix;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ---------------------------------------------------------------- approve

    public function testADeveloperApprovesATask(): void
    {
        [$alice, $bob] = $this->developers('alice', 'bob');
        $task = $this->persistTask($alice);

        $this->service()->approve($task, $bob);

        self::assertSame(1, $task->countApprovals());
        self::assertSame([$bob->getId()], $this->storedApproverIds($task));
        self::assertSame(1, $this->reloaded($task)->countApprovals());
    }

    public function testApprovalsAreKeptInApprovalOrder(): void
    {
        [$alice, $bob, $carol, $dave] = $this->developers('alice', 'bob', 'carol', 'dave');
        $task = $this->persistTask($alice);

        $this->service()->approve($task, $carol);
        $this->service()->approve($task, $dave);
        $this->service()->approve($task, $bob);

        self::assertSame([$carol->getId(), $dave->getId(), $bob->getId()], $this->storedApproverIds($task));
        self::assertSame(3, $task->countApprovals());
    }

    public function testApprovingAgainIsIdempotent(): void
    {
        [$alice, $bob, $carol] = $this->developers('alice', 'bob', 'carol');
        $task = $this->persistTask($alice);
        $this->service()->approve($task, $bob);
        $this->service()->approve($task, $carol);
        $original = $this->storedApproval($task, $bob);

        $this->service()->approve($task, $bob);

        self::assertSame(2, $task->countApprovals());
        self::assertSame([$bob->getId(), $carol->getId()], $this->storedApproverIds($task));
        self::assertSame($original, $this->storedApproval($task, $bob));
    }

    public function testTheCreatorCannotApprove(): void
    {
        [$alice] = $this->developers('alice');
        $task = $this->persistTask($alice);

        try {
            $this->service()->approve($task, $alice);
            self::fail('CreatorCannotApproveException expected.');
        } catch (CreatorCannotApproveException) {
        }

        self::assertSame([], $this->storedApproverIds($task));
        self::assertSame(0, $this->reloaded($task)->countApprovals());
    }

    /**
     * TASK 174: a business refusal does not close the EntityManager (no wrapInTransaction()),
     * so that the same request or worker can keep using it.
     */
    public function testARefusalKeepsTheEntityManagerOpen(): void
    {
        [$alice, $bob] = $this->developers('alice', 'bob');
        $task = $this->persistTask($alice);

        try {
            $this->service()->approve($task, $alice);
            self::fail('CreatorCannotApproveException expected.');
        } catch (CreatorCannotApproveException) {
        }

        self::assertTrue($this->entityManager->isOpen());
        self::assertFalse($this->connection->isTransactionActive());

        $this->service()->approve($task, $bob);
        self::assertSame([$bob->getId()], $this->storedApproverIds($task));
    }

    public function testARefusedWithdrawalKeepsTheEntityManagerOpen(): void
    {
        [$alice, $bob] = $this->developers('alice', 'bob');
        $task = $this->persistTask($alice);
        $this->service()->approve($task, $bob);
        $task->archive($alice, 'Obsolete');
        $this->entityManager->flush();

        try {
            $this->service()->withdraw($task, $bob);
            self::fail('ArchivedTaskException expected.');
        } catch (ArchivedTaskException) {
        }

        self::assertTrue($this->entityManager->isOpen());
        self::assertFalse($this->connection->isTransactionActive());
    }

    public function testAnArchivedTaskCannotBeApproved(): void
    {
        [$alice, $bob] = $this->developers('alice', 'bob');
        $task = $this->persistTask($alice);
        $task->archive($alice, 'Obsolete');
        $this->entityManager->flush();

        try {
            $this->service()->approve($task, $bob);
            self::fail('ArchivedTaskException expected.');
        } catch (ArchivedTaskException $e) {
            self::assertInstanceOf(\DomainException::class, $e);
        }

        self::assertSame([], $this->storedApproverIds($task));
    }

    public function testABlockedTaskCanBeApproved(): void
    {
        [$alice, $bob] = $this->developers('alice', 'bob');
        $task = $this->persistTask($alice, requiredApprovals: 1);
        $task->block($alice, 'Waiting for the API');
        $this->entityManager->flush();

        $this->service()->approve($task, $bob);

        self::assertSame([$bob->getId()], $this->storedApproverIds($task));
        self::assertFalse($this->readyForWork()->isReady($task));
    }

    public function testATaskInAnActiveSprintCanBeApprovedAndWithdrawn(): void
    {
        [$alice, $bob, $carol] = $this->developers('alice', 'bob', 'carol');
        $task = $this->persistTask($alice);
        $this->putInActiveSprint($task);

        $this->service()->approve($task, $bob);
        $this->service()->approve($task, $carol);
        $this->service()->withdraw($task, $bob);

        self::assertSame([$carol->getId()], $this->storedApproverIds($task));
    }

    public function testApprovingCreatesNoComment(): void
    {
        [$alice, $bob] = $this->developers('alice', 'bob');
        $task = $this->persistTask($alice);

        $this->service()->approve($task, $bob);
        $this->service()->withdraw($task, $bob);

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM comment WHERE task_id = ?', [$task->getId()]));
    }

    // ---------------------------------------------------------------- withdraw

    public function testADeveloperWithdrawsHisOwnApprovalOnly(): void
    {
        [$alice, $bob, $carol] = $this->developers('alice', 'bob', 'carol');
        $task = $this->persistTask($alice);
        $this->service()->approve($task, $bob);
        $this->service()->approve($task, $carol);

        $this->service()->withdraw($task, $bob);

        self::assertSame(1, $task->countApprovals());
        self::assertSame([$carol->getId()], $this->storedApproverIds($task));
        self::assertSame(1, $this->reloaded($task)->countApprovals());
    }

    public function testWithdrawingWithoutHavingApprovedIsANoOp(): void
    {
        [$alice, $bob, $carol] = $this->developers('alice', 'bob', 'carol');
        $task = $this->persistTask($alice);
        $this->service()->approve($task, $carol);

        $this->service()->withdraw($task, $bob);
        $this->service()->withdraw($task, $alice);

        self::assertSame([$carol->getId()], $this->storedApproverIds($task));
    }

    public function testAWithdrawnApprovalCanBeGivenAgainAndComesLast(): void
    {
        [$alice, $bob, $carol] = $this->developers('alice', 'bob', 'carol');
        $task = $this->persistTask($alice);
        $this->service()->approve($task, $bob);
        $this->service()->approve($task, $carol);

        // Same Task instance for both calls: each one is flushed on its own.
        $this->service()->withdraw($task, $bob);
        $this->service()->approve($task, $bob);

        self::assertSame([$carol->getId(), $bob->getId()], $this->storedApproverIds($task));
        self::assertSame(2, $this->reloaded($task)->countApprovals());
    }

    public function testApprovalsOfAnArchivedTaskCannotBeWithdrawn(): void
    {
        [$alice, $bob] = $this->developers('alice', 'bob');
        $task = $this->persistTask($alice);
        $this->service()->approve($task, $bob);
        $task->archive($alice, 'Obsolete');
        $this->entityManager->flush();

        try {
            $this->service()->withdraw($task, $bob);
            self::fail('ArchivedTaskException expected.');
        } catch (ArchivedTaskException) {
        }

        self::assertSame([$bob->getId()], $this->storedApproverIds($task));
    }

    // ---------------------------------------------------------------- ready for work

    public function testReadyForWorkIsRecomputedImmediately(): void
    {
        [$alice, $bob, $carol] = $this->developers('alice', 'bob', 'carol');
        $task = $this->persistTask($alice, requiredApprovals: 2);

        $this->service()->approve($task, $bob);
        self::assertFalse($this->readyForWork()->isReady($task));

        $this->service()->approve($task, $carol);
        self::assertTrue($this->readyForWork()->isReady($task));

        $this->service()->withdraw($task, $carol);
        self::assertFalse($this->readyForWork()->isReady($task));
        self::assertFalse($this->readyForWork()->isReady($this->reloaded($task)));
    }

    // ---------------------------------------------------------------- concurrency

    public function testAConcurrentApprovalIsNotLost(): void
    {
        [$alice, $bob, $carol] = $this->developers('alice', 'bob', 'carol');
        $task = $this->staleTask($alice, concurrentlyApproved: $bob);

        $this->service()->approve($task, $carol);

        self::assertSame(2, $task->countApprovals());
        self::assertSame([$bob->getId(), $carol->getId()], $this->storedApproverIds($task));
    }

    public function testAConcurrentApprovalOfTheSameDeveloperIsNotDuplicated(): void
    {
        [$alice, $bob] = $this->developers('alice', 'bob');
        $task = $this->staleTask($alice, concurrentlyApproved: $bob);

        $this->service()->approve($task, $bob);

        self::assertSame(1, $task->countApprovals());
        self::assertSame([$bob->getId()], $this->storedApproverIds($task));
    }

    public function testAConcurrentlyGivenApprovalCanBeWithdrawn(): void
    {
        [$alice, $bob] = $this->developers('alice', 'bob');
        $task = $this->staleTask($alice, concurrentlyApproved: $bob);

        $this->service()->withdraw($task, $bob);

        self::assertSame(0, $task->countApprovals());
        self::assertSame([], $this->storedApproverIds($task));
    }

    public function testWithdrawingKeepsAConcurrentApprovalOfSomeoneElse(): void
    {
        [$alice, $bob, $carol] = $this->developers('alice', 'bob', 'carol');
        $task = $this->persistTask($alice);
        $this->service()->approve($task, $carol);
        $task = $this->reloaded($task);
        self::assertSame(1, $task->countApprovals());
        $carol = $this->entityManager->find(Developer::class, $carol->getId());
        self::assertNotNull($carol);
        $this->insertApproval($task, $bob, '2999-01-01 00:00:00.000000+00');

        $this->service()->withdraw($task, $carol);

        self::assertSame(1, $task->countApprovals());
        self::assertSame([$bob->getId()], $this->storedApproverIds($task));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * A managed task whose (empty) approvals are already loaded, then $concurrentlyApproved
     * approving it from "another request" (a row inserted directly, unknown to the ORM).
     */
    private function staleTask(Developer $creator, Developer $concurrentlyApproved): Task
    {
        $task = $this->reloaded($this->persistTask($creator));
        self::assertSame(0, $task->countApprovals());

        $this->insertApproval($task, $concurrentlyApproved, '2020-01-01 00:00:00.000000+00');

        return $task;
    }

    private function insertApproval(Task $task, Developer $developer, string $approvedAt): void
    {
        $this->connection->insert('approval', [
            'task_id' => $task->getId(),
            'developer_id' => $developer->getId(),
            'approved_at' => $approvedAt,
        ]);
    }

    private function putInActiveSprint(Task $task): void
    {
        $sprint = new Sprint($task->getTeam(), 1, 'Sprint 1');
        $this->entityManager->persist($sprint);
        $this->entityManager->persist(SprintOccurrence::planned($sprint, $task, null));
        $this->entityManager->flush();
        self::assertTrue($sprint->isActive());
    }

    /**
     * @return list<int>
     */
    private function storedApproverIds(Task $task): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT developer_id FROM approval WHERE task_id = ? ORDER BY approved_at, id',
            [$task->getId()],
        ));
    }

    /**
     * @return array<string, mixed>|false
     */
    private function storedApproval(Task $task, Developer $developer): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT id, approved_at FROM approval WHERE task_id = ? AND developer_id = ?',
            [$task->getId(), $developer->getId()],
        );
    }

    /**
     * Managed developers registered with "<name>@example.com" and the capitalized name.
     *
     * @return list<Developer>
     */
    private function developers(string ...$names): array
    {
        /** @var DeveloperRegistration $registration */
        $registration = self::getContainer()->get(DeveloperRegistration::class);
        $ids = [];
        foreach ($names as $name) {
            $ids[] = $registration->register($name.'@example.com', ucfirst($name), self::PASSWORD)->getId();
        }

        return array_map(function (?int $id): Developer {
            $developer = $this->entityManager->find(Developer::class, $id);
            self::assertNotNull($developer);

            return $developer;
        }, $ids);
    }

    /** A backlog task of $creator in a new team, type (associated) and project. */
    private function persistTask(Developer $creator, int $requiredApprovals = 0): Task
    {
        $team = new Team('Approvals '.$this->suffix);
        $type = new TaskType('Approvable '.$this->suffix);
        $project = new Project('Approval actions '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $task = new Task('Approve me', $project, $team, $type, $creator);
        foreach ([$team, $type, $project, $association, $task] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        return $task;
    }

    private function reloaded(Task $task): Task
    {
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Task::class, $task->getId());
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    private function service(): TaskApprovals
    {
        return self::getContainer()->get(TaskApprovals::class);
    }

    private function readyForWork(): ReadyForWork
    {
        return self::getContainer()->get(ReadyForWork::class);
    }
}
