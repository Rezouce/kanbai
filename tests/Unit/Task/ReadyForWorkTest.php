<?php

namespace App\Tests\Unit\Task;

use App\Entity\Approval;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Repository\TaskRepository;
use App\Repository\TeamTaskTypeRepository;
use App\Service\Task\ReadyForWork;
use Doctrine\Common\Collections\Collection;
use PHPUnit\Framework\TestCase;

/**
 * TASK 108 (TASK 073 DoD "Ready for work", "approbations du créateur", "comptes désactivés"):
 * unit tests of App\Service\Task\ReadyForWork::isReady(), repositories stubbed, no database.
 *
 * A task is ready for work iff it is not blocked AND the number of distinct developers who
 * approved it, its creator excluded (approvals of deactivated developers included), is >= the
 * requiredApprovals of the association of its type with its team. Not associated: not ready.
 * evaluateMany() gives the same answer for each task.
 *
 * Entities are not persisted: ids are assigned by reflection, as Doctrine would.
 */
final class ReadyForWorkTest extends TestCase
{
    private int $nextId = 1;
    private Developer $creator;
    private Developer $alice;
    private Developer $bob;
    private Team $team;
    private TaskType $type;
    private Task $task;

    protected function setUp(): void
    {
        $this->creator = $this->withId(new Developer('creator@example.com', 'Creator'));
        $this->alice = $this->withId(new Developer('alice@example.com', 'Alice'));
        $this->bob = $this->withId(new Developer('bob@example.com', 'Bob'));
        $this->team = $this->withId(new Team('Core'));
        $this->type = $this->withId(new TaskType('Feature'));
        $this->task = $this->withId(new Task('Fix the login page', $this->withId(new Project('Kanbai')), $this->team, $this->type, $this->creator));
    }

    public function testATaskIsReadyAsSoonAsCreatedWhenNoApprovalIsRequired(): void
    {
        self::assertTrue($this->readyForWork(0)->isReady($this->task));
    }

    public function testATaskIsReadyWhenTheRequiredApprovalsAreReached(): void
    {
        $this->task->approve($this->alice);
        self::assertFalse($this->readyForWork(2)->isReady($this->task));

        $this->task->approve($this->bob);
        self::assertTrue($this->readyForWork(2)->isReady($this->task));
        self::assertTrue($this->readyForWork(1)->isReady($this->task), 'More approvals than required: ready.');
    }

    public function testATaskWithoutApprovalIsNotReadyWhenApprovalsAreRequired(): void
    {
        self::assertFalse($this->readyForWork(1)->isReady($this->task));
    }

    public function testABlockedTaskIsNeverReady(): void
    {
        $this->task->approve($this->alice);
        $this->task->approve($this->bob);
        $this->task->block($this->alice, 'Waiting for the API');

        self::assertFalse($this->readyForWork(0)->isReady($this->task));
        self::assertFalse($this->readyForWork(2)->isReady($this->task));
    }

    public function testAnUnblockedTaskIsReadyAgain(): void
    {
        $this->task->block($this->alice, 'Waiting for the API');
        $this->task->unblock($this->bob);

        self::assertTrue($this->readyForWork(0)->isReady($this->task));
    }

    public function testATaskWhoseTypeIsNotAssociatedWithItsTeamIsNotReady(): void
    {
        self::assertFalse($this->readyForWork(null)->isReady($this->task));
        self::assertNull($this->readyForWork(null)->requiredApprovalsFor($this->task));
    }

    public function testRequiredApprovalsComeFromTheAssociationOfTheTaskTypeWithItsTeam(): void
    {
        self::assertSame(3, $this->readyForWork(3)->requiredApprovalsFor($this->task));
    }

    public function testAnApprovalOfTheCreatorIsNeverCounted(): void
    {
        // Legacy row: Task::approve() refuses the creator, the raw collection may still hold one.
        $this->addRawApproval($this->creator);
        $this->task->approve($this->alice);

        self::assertSame(2, $this->task->countApprovals(), 'countApprovals() stays the raw count.');
        self::assertFalse($this->readyForWork(2)->isReady($this->task));
        self::assertTrue($this->readyForWork(1)->isReady($this->task));
    }

    public function testOnlyTheCreatorApprovalDoesNotMakeTheTaskReady(): void
    {
        $this->addRawApproval($this->creator);

        self::assertFalse($this->readyForWork(1)->isReady($this->task));
    }

    public function testApprovalsOfDeactivatedDevelopersAreCounted(): void
    {
        $this->task->approve($this->alice);
        $this->task->approve($this->bob);
        $this->alice->deactivate();

        self::assertTrue($this->readyForWork(2)->isReady($this->task));
    }

    public function testADeactivatedCreatorStaysExcluded(): void
    {
        $this->addRawApproval($this->creator);
        $this->creator->deactivate();

        self::assertFalse($this->readyForWork(1)->isReady($this->task));
    }

    public function testAWithdrawnApprovalIsNoLongerCounted(): void
    {
        $this->task->approve($this->alice);
        self::assertTrue($this->readyForWork(1)->isReady($this->task));

        $this->task->withdrawApproval($this->alice);
        self::assertFalse($this->readyForWork(1)->isReady($this->task));
    }

    public function testEvaluateManyGivesTheSameAnswerAsIsReady(): void
    {
        $approved = $this->task;
        $approved->approve($this->alice);

        $blocked = $this->withId(new Task('Blocked', $this->withId(new Project('Other')), $this->team, $this->type, $this->creator));
        $blocked->approve($this->alice);
        $blocked->block($this->bob, 'Waiting');

        $creatorOnly = $this->withId(new Task('Creator only', $this->withId(new Project('Third')), $this->team, $this->type, $this->creator));
        $this->addRawApproval($this->creator, $creatorOnly);

        $readyForWork = $this->readyForWork(1);
        $result = $readyForWork->evaluateMany([$approved, $blocked, $creatorOnly]);

        self::assertSame([
            $approved->getId() => true,
            $blocked->getId() => false,
            $creatorOnly->getId() => false,
        ], $result);
        foreach ([$approved, $blocked, $creatorOnly] as $task) {
            self::assertSame($readyForWork->isReady($task), $result[$task->getId()]);
        }
        self::assertSame([], $readyForWork->evaluateMany([]));
    }

    // ------------------------------------------------------------------ helpers

    /**
     * ReadyForWork whose (team, type) association requires $requiredApprovals (null: the type
     * is not associated with the team).
     */
    private function readyForWork(?int $requiredApprovals): ReadyForWork
    {
        $association = null;
        if (null !== $requiredApprovals) {
            $association = $this->withId(new TeamTaskType($this->team, $this->type));
            $association->changeRequiredApprovals($requiredApprovals);
        }

        $associations = $this->createStub(TeamTaskTypeRepository::class);
        $associations->method('findOneByTeamAndType')->willReturnCallback(
            fn (Team $team, TaskType $type): ?TeamTaskType => $team === $this->team && $type === $this->type ? $association : null,
        );
        $associations->method('findForTeams')->willReturn(null === $association ? [] : [$association]);

        return new ReadyForWork($associations, $this->createStub(TaskRepository::class));
    }

    private function addRawApproval(Developer $developer, ?Task $task = null): void
    {
        $task ??= $this->task;
        $property = new \ReflectionProperty(Task::class, 'approvals');
        /** @var Collection<int, Approval> $approvals */
        $approvals = $property->getValue($task);
        $approvals->add(new Approval($task, $developer, new \DateTimeImmutable()));
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function withId(object $entity): object
    {
        (new \ReflectionProperty($entity, 'id'))->setValue($entity, $this->nextId++);

        return $entity;
    }
}
