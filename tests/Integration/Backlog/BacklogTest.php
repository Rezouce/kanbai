<?php

namespace App\Tests\Integration\Backlog;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Task\Backlog;
use App\Service\Task\BacklogEntry;
use App\Service\Task\BacklogOptions;
use App\Service\Task\ReadyForWork;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 035: backlog of a team, App\Service\Task\Backlog.
 *
 * forTeam(Team $team, BacklogOptions $options): list<App\Service\Task\BacklogEntry>
 *
 * - App\Service\Task\BacklogOptions: final readonly, constructor
 *   (bool $includeDone = false, bool $includeInActiveSprint = false), public properties of the
 *   same names.
 * - App\Service\Task\BacklogEntry: final readonly, public properties
 *   Task $task, bool $inActiveSprint, bool $readyForWork.
 *
 * Rules:
 * - Only the tasks of that team (archived teams included: their backlog stays consultable).
 * - Archived tasks (Task::isArchived()) are never listed, whatever the options.
 * - Ordered by backlogPosition ASC then id ASC: the first entry is the top of the backlog
 *   (highest priority).
 * - Done tasks are hidden unless $includeDone.
 * - Tasks in an active sprint (a sprint of the task not closed, see
 *   SprintOccurrenceRepository::isInActiveSprint()) stay conceptually in the backlog but are
 *   hidden unless $includeInActiveSprint; when shown, inActiveSprint is true. Tasks whose
 *   sprints are all closed are back in the backlog (inActiveSprint false).
 * - readyForWork is the value of ReadyForWork (computed in batch with ReadyForWork::evaluateMany()).
 * - Read only: listing never changes any position nor any task (no flush of task changes).
 */
final class BacklogTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private Backlog $backlog;
    private string $suffix;
    private Developer $alice;
    private Developer $bob;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->backlog = self::getContainer()->get(Backlog::class);
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->newDeveloper('alice@example.com', 'Alice');
        $this->bob = $this->newDeveloper('bob@example.com', 'Bob');
    }

    public function testDefaultOptionsHideDoneAndActiveSprintTasks(): void
    {
        $options = new BacklogOptions();

        self::assertFalse($options->includeDone);
        self::assertFalse($options->includeInActiveSprint);

        $options = new BacklogOptions(includeDone: true, includeInActiveSprint: true);
        self::assertTrue($options->includeDone);
        self::assertTrue($options->includeInActiveSprint);
    }

    public function testOnlyTheTasksOfTheTeamOrderedByPositionThenId(): void
    {
        [$team, $type] = $this->newTeamWithType();
        [$otherTeam, $otherType] = $this->newTeamWithType();
        $bottom = $this->newTask($team, $type, 5);
        $top = $this->newTask($team, $type, -3);
        $firstTie = $this->newTask($team, $type, 0);
        $secondTie = $this->newTask($team, $type, 0);
        $this->newTask($otherTeam, $otherType, -100);

        $entries = $this->backlog->forTeam($team, new BacklogOptions());

        self::assertSame(
            [$top->getId(), $firstTie->getId(), $secondTie->getId(), $bottom->getId()],
            $this->ids($entries),
        );
        foreach ($entries as $entry) {
            self::assertInstanceOf(BacklogEntry::class, $entry);
            self::assertFalse($entry->inActiveSprint);
        }
    }

    public function testATeamWithoutTasksHasAnEmptyBacklog(): void
    {
        [$team] = $this->newTeamWithType();
        [$otherTeam, $otherType] = $this->newTeamWithType();
        $this->newTask($otherTeam, $otherType, 0);

        self::assertSame([], $this->backlog->forTeam($team, new BacklogOptions(true, true)));
    }

    public function testArchivedTasksAreNeverListed(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $kept = $this->newTask($team, $type, 1);
        $archived = $this->newTask($team, $type, 0);
        $this->addToSprint($archived, $this->newSprint($team, 1), closed: true);
        $archived->archive($this->bob, 'Abandoned');
        $this->entityManager->flush();

        foreach ($this->allOptions() as $options) {
            self::assertSame([$kept->getId()], $this->ids($this->backlog->forTeam($team, $options)));
        }
    }

    public function testDoneTasksAreHiddenByDefaultAndShownOnRequest(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $todo = $this->newTask($team, $type, 2);
        $done = $this->newTask($team, $type, 0);
        $inProgress = $this->newTask($team, $type, 1);
        $this->setTaskStatus($done, TaskStatus::Done);
        $this->setTaskStatus($inProgress, TaskStatus::InProgress);

        self::assertSame(
            [$inProgress->getId(), $todo->getId()],
            $this->ids($this->backlog->forTeam($team, new BacklogOptions())),
        );
        self::assertSame(
            [$done->getId(), $inProgress->getId(), $todo->getId()],
            $this->ids($this->backlog->forTeam($team, new BacklogOptions(includeDone: true))),
        );
    }

    public function testActiveSprintTasksAreHiddenByDefaultAndFlaggedWhenShown(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $backlogOnly = $this->newTask($team, $type, 3);
        $inActive = $this->newTask($team, $type, 0);
        $afterClosed = $this->newTask($team, $type, 1);
        $afterClosedNowActive = $this->newTask($team, $type, 2);
        $closed = $this->newSprint($team, 1, closed: true);
        $this->addToSprint($afterClosed, $closed, closed: true);
        $this->addToSprint($afterClosedNowActive, $closed, closed: true);
        $active = $this->newSprint($team, 2);
        $this->addToSprint($inActive, $active, closed: false);
        $this->addToSprint($afterClosedNowActive, $active, closed: false);

        $default = $this->backlog->forTeam($team, new BacklogOptions());
        self::assertSame([$afterClosed->getId(), $backlogOnly->getId()], $this->ids($default));
        self::assertSame([false, false], $this->flags($default));

        $shown = $this->backlog->forTeam($team, new BacklogOptions(includeInActiveSprint: true));
        self::assertSame(
            [$inActive->getId(), $afterClosed->getId(), $afterClosedNowActive->getId(), $backlogOnly->getId()],
            $this->ids($shown),
        );
        self::assertSame([true, false, true, false], $this->flags($shown));
    }

    public function testADoneTaskInAnActiveSprintNeedsBothOptions(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $other = $this->newTask($team, $type, 1);
        $task = $this->newTask($team, $type, 0);
        $this->addToSprint($task, $this->newSprint($team, 1), closed: false);
        $this->setTaskStatus($task, TaskStatus::Done);

        self::assertSame([$other->getId()], $this->ids($this->backlog->forTeam($team, new BacklogOptions())));
        self::assertSame([$other->getId()], $this->ids($this->backlog->forTeam($team, new BacklogOptions(includeDone: true))));
        self::assertSame([$other->getId()], $this->ids($this->backlog->forTeam($team, new BacklogOptions(includeInActiveSprint: true))));

        $both = $this->backlog->forTeam($team, new BacklogOptions(true, true));
        self::assertSame([$task->getId(), $other->getId()], $this->ids($both));
        self::assertSame([true, false], $this->flags($both));
    }

    public function testTheBacklogOfAnArchivedTeamStaysConsultable(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $second = $this->newTask($team, $type, 1);
        $first = $this->newTask($team, $type, 0);
        $team->archive();
        $this->entityManager->flush();

        self::assertSame([$first->getId(), $second->getId()], $this->ids($this->backlog->forTeam($team, new BacklogOptions())));
    }

    public function testListingNeverChangesPositionsNorTasks(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $this->newTask($team, $type, 7);
        $this->newTask($team, $type, 7);
        $done = $this->newTask($team, $type, -2);
        $inSprint = $this->newTask($team, $type, 4);
        $this->setTaskStatus($done, TaskStatus::Done);
        $this->addToSprint($inSprint, $this->newSprint($team, 1), closed: false);
        $before = $this->snapshot($team);

        foreach ($this->allOptions() as $options) {
            $this->backlog->forTeam($team, $options);
            $this->entityManager->flush();
            self::assertSame($before, $this->snapshot($team));
        }
    }

    public function testReadyForWorkIsGivenForEveryEntry(): void
    {
        [$team, $noApprovalType] = $this->newTeamWithType(0);
        $oneApprovalType = $this->newAssociatedType($team, 1);
        $unassociatedType = new TaskType('Task 035 unassociated '.$this->unique());
        $this->entityManager->persist($unassociatedType);
        $readyAtOnce = $this->newTask($team, $noApprovalType, 0);
        $blocked = $this->newTask($team, $noApprovalType, 1);
        $approved = $this->newTask($team, $oneApprovalType, 2);
        $notApproved = $this->newTask($team, $oneApprovalType, 3);
        $unassociated = $this->newTask($team, $unassociatedType, 4);
        $inSprintReady = $this->newTask($team, $noApprovalType, 5);
        $blocked->block($this->bob, 'Waiting for the API');
        $approved->approve($this->bob);
        $this->entityManager->flush();
        $this->addToSprint($inSprintReady, $this->newSprint($team, 1), closed: false);

        $entries = $this->backlog->forTeam($team, new BacklogOptions(includeInActiveSprint: true));

        self::assertSame(
            [$readyAtOnce->getId(), $blocked->getId(), $approved->getId(), $notApproved->getId(), $unassociated->getId(), $inSprintReady->getId()],
            $this->ids($entries),
        );
        self::assertSame([true, false, true, false, false, true], array_map(static fn (BacklogEntry $entry): bool => $entry->readyForWork, $entries));
        /** @var ReadyForWork $readyForWork */
        $readyForWork = self::getContainer()->get(ReadyForWork::class);
        foreach ($entries as $entry) {
            self::assertSame($readyForWork->isReady($entry->task), $entry->readyForWork, 'Task '.$entry->task->getId());
        }
    }

    public function testTheReadyForWorkIsLookedUpInBatchForTheWholeTeam(): void
    {
        [$team, $type] = $this->newTeamWithType(1);
        $this->newTask($team, $type, 0);
        $this->newTask($team, $type, 1);
        $fewQueries = $this->countAssociationQueries(fn () => $this->backlog->forTeam($team, new BacklogOptions()));

        for ($position = 2; $position < 10; ++$position) {
            $this->newTask($team, $type, $position);
        }
        $manyQueries = $this->countAssociationQueries(fn () => $this->backlog->forTeam($team, new BacklogOptions()));

        self::assertLessThanOrEqual(1, $manyQueries, '10 tasks of one team: at most one association query');
        self::assertSame($fewQueries, $manyQueries, 'the number of association queries does not grow with the number of tasks');
    }

    // ---------------------------------------------------------------- helpers

    private function countAssociationQueries(callable $call): int
    {
        $container = self::getContainer();
        self::assertTrue(
            $container->has('doctrine.debug_data_holder'),
            'doctrine.debug_data_holder (Doctrine debug middleware, enabled with kernel.debug) is needed to count queries',
        );
        /** @var DebugDataHolder $holder */
        $holder = $container->get('doctrine.debug_data_holder');
        $holder->reset();

        $call();

        $count = 0;
        foreach ($holder->getData() as $queries) {
            foreach ($queries as $query) {
                if (str_contains(strtolower($query['sql']), 'team_task_type')) {
                    ++$count;
                }
            }
        }

        return $count;
    }

    /**
     * @return list<BacklogOptions>
     */
    private function allOptions(): array
    {
        return [
            new BacklogOptions(),
            new BacklogOptions(includeDone: true),
            new BacklogOptions(includeInActiveSprint: true),
            new BacklogOptions(includeDone: true, includeInActiveSprint: true),
        ];
    }

    /**
     * @param list<BacklogEntry> $entries
     *
     * @return list<int|null>
     */
    private function ids(array $entries): array
    {
        return array_map(static fn (BacklogEntry $entry): ?int => $entry->task->getId(), $entries);
    }

    /**
     * @param list<BacklogEntry> $entries
     *
     * @return list<bool>
     */
    private function flags(array $entries): array
    {
        return array_map(static fn (BacklogEntry $entry): bool => $entry->inActiveSprint, $entries);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function snapshot(Team $team): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT id, backlog_position, status, updated_at, archived_at FROM task WHERE team_id = ? ORDER BY id',
            [$team->getId()],
        );
    }

    private function unique(): string
    {
        return $this->suffix.' '.bin2hex(random_bytes(3));
    }

    /**
     * @return array{Team, TaskType}
     */
    private function newTeamWithType(int $requiredApprovals = 0): array
    {
        $team = new Team('Task 035 team '.$this->unique());
        $this->entityManager->persist($team);
        $type = $this->newAssociatedType($team, $requiredApprovals);

        return [$team, $type];
    }

    private function newAssociatedType(Team $team, int $requiredApprovals): TaskType
    {
        $type = new TaskType('Task 035 type '.$this->unique());
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $this->entityManager->persist($type);
        $this->entityManager->persist($association);
        $this->entityManager->flush();

        return $type;
    }

    private function newTask(Team $team, TaskType $type, int $position): Task
    {
        $project = new Project('Task 035 project '.$this->unique());
        $task = new Task('Backlog task '.$this->unique(), $project, $team, $type, $this->alice);
        $task->setBacklogPosition($position);
        $this->entityManager->persist($project);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return $task;
    }

    /**
     * No transition API yet: the status is set in the database.
     */
    private function setTaskStatus(Task $task, TaskStatus $status): void
    {
        $this->connection->executeStatement('UPDATE task SET status = ? WHERE id = ?', [$status->value, $task->getId()]);
        $this->entityManager->refresh($task);
    }

    private function newSprint(Team $team, int $number, bool $closed = false): Sprint
    {
        $sprint = new Sprint($team, $number, 'Sprint '.$number.' - '.$this->suffix, new \DateTimeImmutable('-'.(10 - $number).' weeks'));
        if ($closed) {
            $sprint->close(new \DateTimeImmutable('-'.(9 - $number).' weeks'));
        }
        $this->entityManager->persist($sprint);
        $this->entityManager->flush();

        return $sprint;
    }

    private function addToSprint(Task $task, Sprint $sprint, bool $closed): void
    {
        $occurrence = SprintOccurrence::planned($sprint, $task, null);
        // The closing data can only be written while the sprint is active (TASK 054).
        if ($closed && $sprint->isActive()) {
            $occurrence->recordClosing($task->getStatus(), 0.0, null);
            $sprint->close(new \DateTimeImmutable('-1 day'));
        }
        $this->entityManager->persist($occurrence);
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
}
