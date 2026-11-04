<?php

namespace App\Tests\Integration\SprintCapacityHistory;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Sprint\SprintCapacityEntry;
use App\Service\Sprint\SprintCapacityHistory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 047: capacity history of a team (App\Service\Sprint\SprintCapacityHistory), read only.
 *
 * Contract: forTeam(Team $team): SprintCapacityHistoryResult
 * - The team's closed sprints (endedAt not null), most recently closed first (endedAt DESC, then
 *   id DESC), at most four (SprintCapacityHistory::SPRINT_COUNT = 4). The active sprint and the
 *   sprints of other teams are ignored.
 * - SprintCapacityEntry (App\Service\Sprint, readonly): public Sprint $sprint,
 *   public float $doneStoryPoints (capacity: sum of the done story points recorded at closing of
 *   the occurrences planned at start, addedAfterStart false; a missing value counts 0),
 *   public float $notPlannedStoryPoints (same sum for the occurrences added during the sprint,
 *   "Not planned", shown separately and never part of the capacity).
 * - SprintCapacityHistoryResult (App\Service\Sprint, readonly): public list<SprintCapacityEntry>
 *   $entries (empty when the team has no closed sprint), averageDoneStoryPoints(): ?float (mean of
 *   the entries' doneStoryPoints, null without entry; reused by the capacity warning, TASK 048).
 */
final class SprintCapacityHistoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private SprintCapacityHistory $history;
    private string $suffix;
    private Developer $creator;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->history = self::getContainer()->get(SprintCapacityHistory::class);
        $this->suffix = bin2hex(random_bytes(4));
        $this->creator = $this->persistDeveloper('creator');
    }

    public function testNoClosedSprintGivesNoHistory(): void
    {
        [$team, $type] = $this->newTeam();

        $result = $this->history->forTeam($team);

        self::assertSame([], $result->entries);
        self::assertNull($result->averageDoneStoryPoints());

        // An active sprint is not part of the history.
        $this->sprint($team, $type, 1, null, [3.0], [1.0]);

        $result = $this->history->forTeam($team);

        self::assertSame([], $result->entries);
        self::assertNull($result->averageDoneStoryPoints());
    }

    public function testTheFourLastClosedSprintsAreListedMostRecentFirst(): void
    {
        [$team, $type] = $this->newTeam();
        $first = $this->sprint($team, $type, 1, '-60 days', [1.0]);
        $second = $this->sprint($team, $type, 2, '-50 days', [2.0]);
        $third = $this->sprint($team, $type, 3, '-40 days', [3.0]);
        $fourth = $this->sprint($team, $type, 4, '-30 days', [4.0]);
        $fifth = $this->sprint($team, $type, 5, '-20 days', [5.0]);
        $this->sprint($team, $type, 6, null, [6.0]);

        $entries = $this->history->forTeam($team)->entries;

        self::assertSame(
            [$fifth->getId(), $fourth->getId(), $third->getId(), $second->getId()],
            array_map(static fn (SprintCapacityEntry $entry): ?int => $entry->sprint->getId(), $entries),
        );
        self::assertNotContains($first->getId(), array_map(static fn (SprintCapacityEntry $entry): ?int => $entry->sprint->getId(), $entries));
        self::assertSame([5.0, 4.0, 3.0, 2.0], array_map(static fn (SprintCapacityEntry $entry): float => $entry->doneStoryPoints, $entries));
    }

    public function testFewerThanFourClosedSprintsAreAllListed(): void
    {
        [$team, $type] = $this->newTeam();
        $first = $this->sprint($team, $type, 1, '-20 days', [2.0]);
        $second = $this->sprint($team, $type, 2, '-10 days', [4.0]);

        $result = $this->history->forTeam($team);

        self::assertSame(
            [$second->getId(), $first->getId()],
            array_map(static fn (SprintCapacityEntry $entry): ?int => $entry->sprint->getId(), $result->entries),
        );
        self::assertEqualsWithDelta(3.0, $result->averageDoneStoryPoints(), 1e-9);
    }

    public function testTheCapacitySumsTheDoneStoryPointsOfThePlannedTasksOnly(): void
    {
        [$team, $type] = $this->newTeam();
        $this->sprint($team, $type, 1, '-10 days', [3.0, 2.5, 0.0, null], [5.0, 1.5]);

        $entry = $this->history->forTeam($team)->entries[0];

        self::assertEqualsWithDelta(5.5, $entry->doneStoryPoints, 1e-9);
        self::assertEqualsWithDelta(6.5, $entry->notPlannedStoryPoints, 1e-9);
    }

    public function testASprintWithoutNotPlannedTaskHasAZeroNotPlannedVolume(): void
    {
        [$team, $type] = $this->newTeam();
        $this->sprint($team, $type, 1, '-10 days', [3.0]);

        $entry = $this->history->forTeam($team)->entries[0];

        self::assertSame(0.0, $entry->notPlannedStoryPoints);
        self::assertSame(3.0, $entry->doneStoryPoints);
    }

    public function testASprintWithOnlyNotPlannedTasksHasAZeroCapacity(): void
    {
        [$team, $type] = $this->newTeam();
        $this->sprint($team, $type, 1, '-10 days', [], [4.0]);

        $result = $this->history->forTeam($team);

        self::assertCount(1, $result->entries);
        self::assertSame(0.0, $result->entries[0]->doneStoryPoints);
        self::assertSame(4.0, $result->entries[0]->notPlannedStoryPoints);
        self::assertSame(0.0, $result->averageDoneStoryPoints());
    }

    public function testTheAverageExcludesTheNotPlannedTasks(): void
    {
        [$team, $type] = $this->newTeam();
        $this->sprint($team, $type, 1, '-40 days', [10.0], [100.0]);
        $this->sprint($team, $type, 2, '-30 days', [20.0]);
        $this->sprint($team, $type, 3, '-20 days', [30.0], [7.0]);
        $this->sprint($team, $type, 4, '-10 days', [40.0]);

        self::assertEqualsWithDelta(25.0, $this->history->forTeam($team)->averageDoneStoryPoints(), 1e-9);
    }

    public function testTheSprintsOfOtherTeamsAreIgnored(): void
    {
        [$team, $type] = $this->newTeam();
        [$other, $otherType] = $this->newTeam();
        $mine = $this->sprint($team, $type, 1, '-20 days', [2.0]);
        $this->sprint($other, $otherType, 1, '-10 days', [8.0]);

        $entries = $this->history->forTeam($team)->entries;

        self::assertCount(1, $entries);
        self::assertSame($mine->getId(), $entries[0]->sprint->getId());
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array{Team, TaskType}
     */
    private function newTeam(): array
    {
        $team = new Team('Capacity team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Capacity type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $this->entityManager->persist($team);
        $this->entityManager->persist($type);
        $this->entityManager->persist(new TeamTaskType($team, $type));
        $this->entityManager->flush();

        return [$team, $type];
    }

    /**
     * A sprint of the team, closed at $endedAt (null: still active), with one planned occurrence per
     * value of $plannedDone and one occurrence added during the sprint per value of $notPlannedDone
     * (the done story points recorded at closing; null: no closing data).
     *
     * @param list<?float> $plannedDone
     * @param list<?float> $notPlannedDone
     */
    private function sprint(Team $team, TaskType $type, int $number, ?string $endedAt, array $plannedDone, array $notPlannedDone = []): Sprint
    {
        $startedAt = new \DateTimeImmutable((null === $endedAt ? 'now' : $endedAt).' -14 days');
        $sprint = new Sprint($team, $number, 'Sprint '.$number.' - '.$team->getName(), $startedAt);
        $this->entityManager->persist($sprint);

        foreach ($plannedDone as $done) {
            $occurrence = SprintOccurrence::planned($sprint, $this->persistTask($team, $type, 8.0), 8.0);
            $this->record($occurrence, $done);
        }
        foreach ($notPlannedDone as $done) {
            $occurrence = SprintOccurrence::addedDuringSprint($sprint, $this->persistTask($team, $type, 8.0));
            $this->record($occurrence, $done);
        }

        if (null !== $endedAt) {
            $sprint->close(new \DateTimeImmutable($endedAt));
        }
        $this->entityManager->flush();

        return $sprint;
    }

    private function record(SprintOccurrence $occurrence, ?float $done): void
    {
        if (null !== $done) {
            $occurrence->recordClosing(TaskStatus::Done, $done, null, null);
        }
        $this->entityManager->persist($occurrence);
    }

    private function persistTask(Team $team, TaskType $type, ?float $storyPoints): Task
    {
        $project = new Project('Capacity project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task('Capacity task', $project, $team, $type, $this->creator);
        $task->setStoryPoints($storyPoints);
        $this->entityManager->persist($project);
        $this->entityManager->persist($task);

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
}
