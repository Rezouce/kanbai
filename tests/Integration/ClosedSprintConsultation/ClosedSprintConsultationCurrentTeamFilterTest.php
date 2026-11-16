<?php

namespace App\Tests\Integration\ClosedSprintConsultation;

use App\Domain\Task\TaskStatus;
use App\Dto\TaskFilters;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Sprint\ClosedSprintConsultation;
use App\Service\Sprint\ClosedSprintItem;
use App\Service\Sprint\MeetingReport;
use App\Service\Sprint\MeetingReportRow;
use App\Service\Sprint\SprintClosing;
use App\Service\Task\TaskTeamChange;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 157 (replaces the TASK 124 rule, decision in Kanbai.md §15):
 * ClosedSprintConsultation::get($sprintId, TaskFilters) filters the team on the current team of
 * the task, not on the team of the sprint. A task T of the sprint S (team A) moved to team B once S
 * is closed (TaskTeamChange::move()) is found in S for teamIds [B] and is not listed for
 * teamIds [A]. MeetingReport, built on the consultation, follows. Historical data is untouched
 * (the occurrence keeps its sprint, the sprint keeps its team).
 */
final class ClosedSprintConsultationCurrentTeamFilterTest extends KernelTestCase
{
    private string $suffix;
    private Developer $author;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->suffix = bin2hex(random_bytes(4));
        $this->author = new Developer('origin-'.$this->suffix.'@example.com', 'Origin '.$this->suffix);
        $this->author->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->em()->persist($this->author);
        $this->em()->flush();
    }

    public function testTheTeamFilterReadsTheCurrentTeamOfTheTaskAfterItMoved(): void
    {
        [$teamA, $teamB, $sprint, $moved, $stayed] = $this->closedSprintThenMove();
        $sprintId = (int) $sprint->getId();

        $forB = $this->consultation()->get($sprintId, new TaskFilters(teamIds: [(int) $teamB->getId()]));
        self::assertSame($teamA->getId(), $forB->sprint->getTeam()->getId());
        self::assertSame([$moved->getId()], $this->taskIds($forB->items));

        $forA = $this->consultation()->get($sprintId, new TaskFilters(teamIds: [(int) $teamA->getId()]));
        self::assertSame([$stayed->getId()], $this->taskIds($forA->items));

        // Values of one filter are ORed.
        $forBoth = $this->consultation()->get($sprintId, new TaskFilters(teamIds: [(int) $teamB->getId(), (int) $teamA->getId()]));
        self::assertSame([$moved->getId(), $stayed->getId()], $this->taskIds($forBoth->items));

        // No filter: unchanged by the move.
        self::assertSame([$moved->getId(), $stayed->getId()], $this->taskIds($this->consultation()->get($sprintId)->items));

        $this->assertHistoryUntouched($sprint, $teamA, $teamB, $moved, $stayed);
    }

    public function testTheMeetingReportFollowsTheCurrentTeamOfTheTask(): void
    {
        [$teamA, $teamB, $sprint, $moved] = $this->closedSprintThenMove();
        $sprintId = (int) $sprint->getId();

        $forB = $this->meetingReport()->get($sprintId, new TaskFilters(teamIds: [(int) $teamB->getId()]));
        self::assertSame(['Moved task'], $this->titles($forB->rows));
        self::assertSame($this->occurrenceId($sprint, $moved), $forB->rows[0]->id);

        $forA = $this->meetingReport()->get($sprintId, new TaskFilters(teamIds: [(int) $teamA->getId()]));
        self::assertSame(['Stayed task'], $this->titles($forA->rows));
    }

    public function testTheTeamFilterIsAndedWithTheOtherFilters(): void
    {
        [$teamA, $teamB, $sprint, $moved] = $this->closedSprintThenMove();
        $sprintId = (int) $sprint->getId();

        // Status recorded at the end of the sprint: the moved task ended in progress.
        $filters = new TaskFilters(teamIds: [(int) $teamB->getId()], statuses: [TaskStatus::InProgress]);
        self::assertSame([$moved->getId()], $this->taskIds($this->consultation()->get($sprintId, $filters)->items));

        $filters = new TaskFilters(teamIds: [(int) $teamA->getId()], statuses: [TaskStatus::InProgress]);
        self::assertSame([], $this->taskIds($this->consultation()->get($sprintId, $filters)->items));
    }

    /**
     * Sprint S of team A with T (in progress, will move) and U (done, stays), S closed, then T moved
     * to team B through TaskTeamChange.
     *
     * @return array{Team, Team, Sprint, Task, Task}
     */
    private function closedSprintThenMove(): array
    {
        $type = $this->persistType();
        $teamA = $this->persistTeamWith($type, 'A');
        $teamB = $this->persistTeamWith($type, 'B');
        $sprint = $this->persistSprint($teamA);

        $moved = $this->persistTask($teamA, $type, 'Moved task', 0, 3.0, TaskStatus::InProgress);
        $this->persistPlanned($sprint, $moved, 3.0);
        $stayed = $this->persistTask($teamA, $type, 'Stayed task', 1, 2.0, TaskStatus::Done);
        $this->persistPlanned($sprint, $stayed, 2.0);

        /** @var SprintClosing $closing */
        $closing = static::getContainer()->get('test.'.SprintClosing::class);
        $closing->close((int) $teamA->getId(), [
            (int) $moved->getId() => ['done' => 1.0, 'remaining' => 2.0, 'comment' => 'Not finished'],
            (int) $stayed->getId() => ['done' => 2.0, 'remaining' => null],
        ], $this->managed(Developer::class, $this->author->getId()));
        $this->em()->clear();

        /** @var TaskTeamChange $teamChange */
        $teamChange = static::getContainer()->get(TaskTeamChange::class);
        $teamChange->move(
            $this->managed(Task::class, $moved->getId()),
            $this->managed(Team::class, $teamB->getId()),
            null,
            $this->managed(Developer::class, $this->author->getId()),
        );
        $this->em()->clear();
        self::assertSame($teamB->getId(), $this->storedTaskTeamId($moved));

        return [$teamA, $teamB, $sprint, $moved, $stayed];
    }

    private function assertHistoryUntouched(Sprint $sprint, Team $teamA, Team $teamB, Task $moved, Task $stayed): void
    {
        self::assertSame($teamA->getId(), (int) $this->connection()->fetchOne('SELECT team_id FROM sprint WHERE id = ?', [$sprint->getId()]));
        self::assertNotNull($this->occurrenceId($sprint, $moved));
        self::assertNotNull($this->occurrenceId($sprint, $stayed));
        self::assertSame($teamB->getId(), $this->storedTaskTeamId($moved));
        self::assertSame($teamA->getId(), $this->storedTaskTeamId($stayed));
    }

    /**
     * @param list<ClosedSprintItem> $items
     *
     * @return list<?int>
     */
    private function taskIds(array $items): array
    {
        return array_map(static fn (ClosedSprintItem $item): ?int => $item->occurrence->getTask()->getId(), $items);
    }

    /**
     * @param list<MeetingReportRow> $rows
     *
     * @return list<string>
     */
    private function titles(array $rows): array
    {
        return array_map(static fn (MeetingReportRow $row): string => $row->title, $rows);
    }

    private function occurrenceId(Sprint $sprint, Task $task): ?int
    {
        $id = $this->connection()->fetchOne(
            'SELECT id FROM sprint_occurrence WHERE sprint_id = ? AND task_id = ?',
            [$sprint->getId(), $task->getId()],
        );

        return false === $id ? null : (int) $id;
    }

    private function storedTaskTeamId(Task $task): int
    {
        return (int) $this->connection()->fetchOne('SELECT team_id FROM task WHERE id = ?', [$task->getId()]);
    }

    private function consultation(): ClosedSprintConsultation
    {
        /** @var ClosedSprintConsultation $service */
        $service = static::getContainer()->get('test.'.ClosedSprintConsultation::class);

        return $service;
    }

    private function meetingReport(): MeetingReport
    {
        /** @var MeetingReport $service */
        $service = static::getContainer()->get(MeetingReport::class);

        return $service;
    }

    private function persistType(): TaskType
    {
        $type = new TaskType('Origin type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $this->em()->persist($type);
        $this->em()->flush();

        return $type;
    }

    private function persistTeamWith(TaskType $type, string $name): Team
    {
        $team = new Team('Origin team '.$name.' '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $this->managed(TaskType::class, $type->getId()));
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired(false);
        $this->em()->persist($team);
        $this->em()->persist($association);
        $this->em()->flush();

        return $team;
    }

    private function persistSprint(Team $team): Sprint
    {
        $team = $this->managed(Team::class, $team->getId());
        $sprint = new Sprint($team, 1, 'Sprint 1 - '.$team->getName(), new \DateTimeImmutable('-10 days'));
        $this->em()->persist($sprint);
        $this->em()->flush();

        return $sprint;
    }

    private function persistPlanned(Sprint $sprint, Task $task, ?float $planned): void
    {
        $this->em()->persist(SprintOccurrence::planned(
            $this->managed(Sprint::class, $sprint->getId()),
            $this->managed(Task::class, $task->getId()),
            $planned,
        ));
        $this->em()->flush();
    }

    private function persistTask(Team $team, TaskType $type, string $title, int $position, float $storyPoints, TaskStatus $status): Task
    {
        $project = new Project('Origin project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task(
            $title,
            $project,
            $this->managed(Team::class, $team->getId()),
            $this->managed(TaskType::class, $type->getId()),
            $this->managed(Developer::class, $this->author->getId()),
        );
        $task->setBacklogPosition($position);
        $task->setStoryPoints($storyPoints);
        $task->moveToStatus($status);
        $this->em()->persist($project);
        $this->em()->persist($task);
        $this->em()->flush();

        return $task;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function managed(string $class, ?int $id): object
    {
        $entity = $this->em()->find($class, $id);
        self::assertNotNull($entity);

        return $entity;
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
