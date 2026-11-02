<?php

namespace App\Tests\Integration\ReadyForWork;

use App\Domain\Task\Exception\CreatorCannotApproveException;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Task\ReadyForWork;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 023 (minimal, completed by TASK 037): the "Ready for work" tag
 * (App\Service\Task\ReadyForWork).
 *
 * Contract:
 * - isReady(Task $task): bool -- computed on the fly, never stored, so that rule changes
 *   apply immediately to existing tasks. True iff:
 *   - the task is not blocked, AND
 *   - $task->countApprovals() (approvals of developers other than the creator, one per
 *     developer; approvals of deactivated developers still count) >= the requiredApprovals
 *     of the task's (team, type) association.
 *   When the task's type is not (or no longer) associated with its team: false.
 *   requiredApprovals = 0: ready as soon as created, unless blocked.
 *
 * Fetched with static::getContainer()->get(ReadyForWork::class): it must stay available in
 * the test container (used by another service/controller, or a public `test.` alias).
 */
final class ReadyForWorkTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private ReadyForWork $readyForWork;
    private string $suffix;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->readyForWork = self::getContainer()->get(ReadyForWork::class);
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testATaskIsReadyAsSoonAsCreatedWhenNoApprovalIsRequired(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        [$team, $type] = $this->persistTeamWithType(0);

        $task = $this->persistTask($team, $type, $alice);

        self::assertTrue($this->readyForWork->isReady($task));
    }

    public function testATaskBecomesReadyOnceItHasTheRequiredNumberOfApprovals(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        [$team, $type] = $this->persistTeamWithType(2);
        $task = $this->persistTask($team, $type, $alice);

        self::assertFalse($this->readyForWork->isReady($task), '0 of 2 approvals');

        $task->approve($bob);
        $this->entityManager->flush();
        self::assertFalse($this->readyForWork->isReady($task), '1 of 2 approvals');

        $task->approve($carol);
        $this->entityManager->flush();
        self::assertTrue($this->readyForWork->isReady($task), '2 of 2 approvals');
    }

    public function testTheTagIsComputedFromTheStoredStateOfAReloadedTask(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        [$team, $type] = $this->persistTeamWithType(1);
        $task = $this->persistTask($team, $type, $alice);
        $task->approve($bob);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $reloaded = $this->entityManager->find(Task::class, $task->getId());
        self::assertNotNull($reloaded);

        self::assertTrue($this->readyForWork->isReady($reloaded));
    }

    public function testTheApprovalOfADeveloperCountsOnlyOnce(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        [$team, $type] = $this->persistTeamWithType(2);
        $task = $this->persistTask($team, $type, $alice);

        $task->approve($bob);
        $task->approve($bob);
        $this->entityManager->flush();

        self::assertFalse($this->readyForWork->isReady($task));
    }

    public function testTheCreatorNeverCountsAsAnApprover(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        [$team, $type] = $this->persistTeamWithType(1);
        $task = $this->persistTask($team, $type, $alice);

        try {
            $task->approve($alice);
            self::fail('CreatorCannotApproveException expected');
        } catch (CreatorCannotApproveException) {
        }

        self::assertFalse($this->readyForWork->isReady($task));
    }

    public function testApprovalsOfADeactivatedDeveloperStillCount(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        [$team, $type] = $this->persistTeamWithType(1);
        $task = $this->persistTask($team, $type, $alice);
        $task->approve($bob);
        $this->entityManager->flush();

        $bob->deactivate();
        $this->entityManager->flush();
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Task::class, $task->getId());
        self::assertNotNull($reloaded);

        self::assertTrue($this->readyForWork->isReady($reloaded));
    }

    public function testABlockedTaskIsNeverReadyAndUnblockingMakesItReadyAgain(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        [$team, $type] = $this->persistTeamWithType(1);
        $task = $this->persistTask($team, $type, $alice);
        $task->approve($bob);
        $this->entityManager->flush();
        self::assertTrue($this->readyForWork->isReady($task));

        $task->block($bob, 'Waiting for the API contract');
        $this->entityManager->flush();
        self::assertFalse($this->readyForWork->isReady($task), 'blocked');

        $task->unblock($bob);
        $this->entityManager->flush();
        self::assertTrue($this->readyForWork->isReady($task), 'unblocked');
    }

    public function testABlockedTaskIsNotReadyEvenWhenNoApprovalIsRequired(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        [$team, $type] = $this->persistTeamWithType(0);
        $task = $this->persistTask($team, $type, $alice);

        $task->block($alice, 'Waiting for the API contract');
        $this->entityManager->flush();

        self::assertFalse($this->readyForWork->isReady($task));
    }

    public function testATaskWhoseTypeIsNotAssociatedWithItsTeamIsNotReady(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Unassociated');
        $task = $this->persistTask($team, $type, $alice);

        self::assertFalse($this->readyForWork->isReady($task));
    }

    public function testATaskIsNoLongerReadyOnceItsTypeIsNoLongerAssociatedWithItsTeam(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        [$team, $type, $association] = $this->persistTeamWithType(0);
        $task = $this->persistTask($team, $type, $alice);
        self::assertTrue($this->readyForWork->isReady($task));

        $this->entityManager->remove($association);
        $this->entityManager->flush();

        self::assertFalse($this->readyForWork->isReady($task));
    }

    public function testTheRulesOfTheTasksOwnTeamApply(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        [$team, $type] = $this->persistTeamWithType(2);
        $other = $this->persistTeam('Platform');
        $this->persistAssociation($other, $type, 0);
        $task = $this->persistTask($team, $type, $alice);

        self::assertFalse($this->readyForWork->isReady($task));
    }

    // ---------------------------------------------------------------- helpers

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = self::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, 'S3cret-password!');
    }

    /**
     * @return array{Team, TaskType, TeamTaskType}
     */
    private function persistTeamWithType(int $requiredApprovals): array
    {
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');

        return [$team, $type, $this->persistAssociation($team, $type, $requiredApprovals)];
    }

    private function persistTeam(string $name): Team
    {
        $team = new Team($name);
        $this->entityManager->persist($team);
        $this->entityManager->flush();

        return $team;
    }

    /** Type names get a random suffix so that they never collide with seeded or other types. */
    private function persistType(string $name): TaskType
    {
        $type = new TaskType($name.' '.$this->suffix);
        $this->entityManager->persist($type);
        $this->entityManager->flush();

        return $type;
    }

    private function persistAssociation(Team $team, TaskType $type, int $requiredApprovals): TeamTaskType
    {
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $this->entityManager->persist($association);
        $this->entityManager->flush();

        return $association;
    }

    private function persistTask(Team $team, TaskType $type, Developer $creator): Task
    {
        $project = new Project('Project '.bin2hex(random_bytes(6)));
        $task = new Task('A task', $project, $team, $type, $creator);
        $this->entityManager->persist($project);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return $task;
    }
}
