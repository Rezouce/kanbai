<?php

namespace App\Tests\Integration\SprintTaskSelection;

use App\Domain\Sprint\Exception\EmptySprintSelectionException;
use App\Domain\Sprint\Exception\InvalidSprintSelectionBoundException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\TeamHasActiveSprintException;
use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Sprint\SprintTaskSelection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 045: selecting the tasks of a sprint to start (App\Service\Sprint\SprintTaskSelection).
 *
 * Contract: select(int $teamId, int $boundTaskId): list<Task>
 * - The team is checked like App\Service\Sprint\SprintTeamSelection::select() (unknown or
 *   archived: InvalidSprintTeamException; active sprint: TeamHasActiveSprintException).
 * - The candidates are the whole backlog of the team (App\Service\Task\Backlog, no filter, in
 *   backlog order): Done and archived tasks are excluded automatically.
 * - The tasks from the top down to the bound (included) are selected, the first task not Ready
 *   for work (App\Service\Task\ReadyForWork) stops the selection (App\Domain\Sprint\SprintSelectionBound).
 * - InvalidSprintSelectionBoundException: the bound is not a candidate (unknown, other team,
 *   Done, archived). EmptySprintSelectionException (\DomainException): nothing selected.
 * - Missing story points do not prevent the selection (checked at the start, TASK 049).
 * - Read only: nothing is written.
 */
final class SprintTaskSelectionTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private SprintTaskSelection $selection;
    private string $suffix;
    private Developer $creator;
    private Developer $approver;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->selection = self::getContainer()->get(SprintTaskSelection::class);
        $this->suffix = bin2hex(random_bytes(4));
        $this->creator = $this->persistDeveloper('creator');
        $this->approver = $this->persistDeveloper('approver');
    }

    public function testTheExampleOfTheSpecification(): void
    {
        [$team, $ready, $notReady] = $this->newTeam();
        $tasks = [];
        foreach ([true, true, true, false, true, false] as $position => $isReady) {
            $tasks[] = $this->persistTask($team, $isReady ? $ready : $notReady, $position);
        }

        // TASK 121: the bound must be Ready for work, the 5th task (ready, below the not-ready 4th).
        $selected = $this->selection->select($team->getId(), $tasks[4]->getId());

        self::assertSame($this->ids(\array_slice($tasks, 0, 3)), $this->ids($selected));
    }

    public function testTheBoundIsIncludedAndNothingBelowItIsSelected(): void
    {
        [$team, $ready] = $this->newTeam();
        $first = $this->persistTask($team, $ready, 0);
        $second = $this->persistTask($team, $ready, 1);
        $this->persistTask($team, $ready, 2);

        self::assertSame($this->ids([$first, $second]), $this->ids($this->selection->select($team->getId(), $second->getId())));
    }

    public function testTheSelectionFollowsTheBacklogOrder(): void
    {
        [$team, $ready, $notReady] = $this->newTeam();
        $low = $this->persistTask($team, $ready, 10);
        $blocker = $this->persistTask($team, $notReady, 5);
        $top = $this->persistTask($team, $ready, -5);

        self::assertSame($this->ids([$top]), $this->ids($this->selection->select($team->getId(), $low->getId())));

        // Reordered before selecting: the not-ready task goes to the bottom.
        $blocker->setBacklogPosition(20);
        $this->entityManager->flush();
        // TASK 121: the bound must be Ready for work, a ready task at the bottom, below the blocker.
        $bottom = $this->persistTask($team, $ready, 30);

        self::assertSame($this->ids([$top, $low]), $this->ids($this->selection->select($team->getId(), $bottom->getId())));
    }

    public function testDoneTasksAreExcludedAndDoNotStopTheSelection(): void
    {
        [$team, $ready] = $this->newTeam();
        $first = $this->persistTask($team, $ready, 0);
        $done = $this->persistTask($team, $ready, 1);
        $done->moveToStatus(TaskStatus::Done);
        $last = $this->persistTask($team, $ready, 2);
        $this->entityManager->flush();

        self::assertSame($this->ids([$first, $last]), $this->ids($this->selection->select($team->getId(), $last->getId())));
    }

    public function testABlockedTaskStopsTheSelection(): void
    {
        [$team, $ready] = $this->newTeam();
        $first = $this->persistTask($team, $ready, 0);
        $blocked = $this->persistTask($team, $ready, 1);
        $last = $this->persistTask($team, $ready, 2);
        $blocked->block($this->approver, 'Waiting for the API');
        $this->entityManager->flush();

        self::assertSame($this->ids([$first]), $this->ids($this->selection->select($team->getId(), $last->getId())));
    }

    public function testMissingRequiredStoryPointsDoNotPreventTheSelection(): void
    {
        [$team, $ready] = $this->newTeam(storyPointsRequired: true);
        $task = $this->persistTask($team, $ready, 0);

        self::assertNull($task->getStoryPoints());
        self::assertSame($this->ids([$task]), $this->ids($this->selection->select($team->getId(), $task->getId())));
    }

    public function testAnEmptySelectionIsRefused(): void
    {
        [$team, $ready, $notReady] = $this->newTeam();
        $this->persistTask($team, $notReady, 0);
        $bound = $this->persistTask($team, $ready, 1);

        $this->expectException(EmptySprintSelectionException::class);

        $this->selection->select($team->getId(), $bound->getId());
    }

    public function testADoneBoundIsRefused(): void
    {
        [$team, $ready] = $this->newTeam();
        $this->persistTask($team, $ready, 0);
        $done = $this->persistTask($team, $ready, 1);
        $done->moveToStatus(TaskStatus::Done);
        $this->entityManager->flush();

        $this->expectException(InvalidSprintSelectionBoundException::class);

        $this->selection->select($team->getId(), $done->getId());
    }

    public function testAnArchivedBoundIsRefused(): void
    {
        [$team, $ready] = $this->newTeam();
        $this->persistTask($team, $ready, 0);
        $archived = $this->persistTask($team, $ready, 1);
        $archived->archive($this->creator, 'Obsolete');
        $this->entityManager->flush();

        $this->expectException(InvalidSprintSelectionBoundException::class);

        $this->selection->select($team->getId(), $archived->getId());
    }

    public function testABoundOfAnotherTeamIsRefused(): void
    {
        [$team, $ready] = $this->newTeam();
        [$other, $otherReady] = $this->newTeam();
        $this->persistTask($team, $ready, 0);
        $foreign = $this->persistTask($other, $otherReady, 0);

        $this->expectException(InvalidSprintSelectionBoundException::class);

        $this->selection->select($team->getId(), $foreign->getId());
    }

    public function testAnUnknownBoundIsRefused(): void
    {
        [$team, $ready] = $this->newTeam();
        $this->persistTask($team, $ready, 0);

        $this->expectException(InvalidSprintSelectionBoundException::class);

        $this->selection->select($team->getId(), 999999999);
    }

    public function testAnArchivedTeamIsRefused(): void
    {
        [$team, $ready] = $this->newTeam();
        $task = $this->persistTask($team, $ready, 0);
        $team->archive();
        $this->entityManager->flush();

        $this->expectException(InvalidSprintTeamException::class);

        $this->selection->select($team->getId(), $task->getId());
    }

    public function testATeamWithAnActiveSprintIsRefused(): void
    {
        [$team, $ready] = $this->newTeam();
        $task = $this->persistTask($team, $ready, 0);
        $this->entityManager->persist(new Sprint($team, 1, 'Sprint 1 - '.$team->getName(), new \DateTimeImmutable('-1 day')));
        $this->entityManager->flush();

        $this->expectException(TeamHasActiveSprintException::class);

        $this->selection->select($team->getId(), $task->getId());
    }

    public function testTheExceptionsAreDomainExceptions(): void
    {
        self::assertTrue(is_subclass_of(EmptySprintSelectionException::class, \DomainException::class));
        self::assertTrue(is_subclass_of(InvalidSprintSelectionBoundException::class, \DomainException::class));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * A team with a type always Ready for work (no approval) and a type never ready (one
     * approval required, none given).
     *
     * @return array{Team, TaskType, TaskType}
     */
    private function newTeam(bool $storyPointsRequired = false): array
    {
        $team = new Team('Selection team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $this->entityManager->persist($team);

        return [$team, $this->newType($team, 0, $storyPointsRequired), $this->newType($team, 1, false)];
    }

    private function newType(Team $team, int $requiredApprovals, bool $storyPointsRequired): TaskType
    {
        $type = new TaskType('Selection type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $association->changeStoryPointsRequired($storyPointsRequired);
        $this->entityManager->persist($type);
        $this->entityManager->persist($association);
        $this->entityManager->flush();

        return $type;
    }

    private function persistTask(Team $team, TaskType $type, int $position): Task
    {
        $project = new Project('Selection project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task('Selection task '.$position, $project, $team, $type, $this->creator);
        $task->setBacklogPosition($position);
        $this->entityManager->persist($project);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return $task;
    }

    private function persistDeveloper(string $name): Developer
    {
        $developer = new Developer($name.'.'.$this->suffix.'@example.com', ucfirst($name));
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    /**
     * @param list<Task> $tasks
     *
     * @return list<int|null>
     */
    private function ids(array $tasks): array
    {
        return array_map(static fn (Task $task): ?int => $task->getId(), $tasks);
    }
}
