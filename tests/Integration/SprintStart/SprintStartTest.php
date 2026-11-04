<?php

namespace App\Tests\Integration\SprintStart;

use App\Domain\Sprint\Exception\EmptySprintSelectionException;
use App\Domain\Sprint\Exception\InvalidSprintStartTaskException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\SprintStartRefusedException;
use App\Domain\Sprint\Exception\TeamHasActiveSprintException;
use App\Domain\Sprint\ExpectedStatus;
use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Repository\SprintOccurrenceRepository;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Sprint\SprintStart;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 050: App\Service\Sprint\SprintStart, the manual start of a sprint.
 *
 * Contract:
 * - start(int $teamId, array<int, ?float> $plannedByTaskId, bool $confirmMissingStoryPoints): Sprint
 *   $plannedByTaskId: the selected tasks (task id => planned story points, null = empty).
 *   Runs in its own transaction (EntityManager::wrapInTransaction()), reuses
 *   App\Service\Sprint\SprintStartValidation (team row locked first), and writes everything or
 *   nothing. Returns the persisted (flushed) sprint.
 * - Errors: those of SprintStartValidation (InvalidSprintTeamException: unknown or archived team,
 *   TeamHasActiveSprintException, EmptySprintSelectionException, InvalidSprintStartTaskException),
 *   plus App\Domain\Sprint\Exception\SprintStartRefusedException when the validation result does
 *   not allow the start (a task refused, an invalid planned value, or the missing story points
 *   warning not confirmed). Nothing is written on error, and on these business errors the
 *   entity manager stays open (the transaction is rolled back, the EM is not closed), so the
 *   caller may try again.
 * - The sprint: number = the team's highest sprint number (closed sprints included) + 1, starting
 *   at 1, independent per team; name "Sprint <number> - <team name>" (no way to change it);
 *   startedAt = the moment of the call; active (endedAt null).
 * - Each selected task becomes a planned occurrence (SprintOccurrence::planned(), planned story
 *   points kept, expected status ExpectedStatus::forPlanned()). A task that never took part in a
 *   sprint enters in To do; a task that already did keeps its current status. The occurrence's
 *   statusAtStart is the status once in the sprint.
 */
final class SprintStartTest extends KernelTestCase
{
    private string $suffix;
    private Developer $alice;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->suffix = bin2hex(random_bytes(4));
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);
        $this->alice = $registration->register('alice-'.$this->suffix.'@example.com', 'Alice', 'S3cret-password!');
    }

    public function testStartsTheFirstSprintOfTheTeam(): void
    {
        [$team, $type] = $this->newTeam(false);
        $first = $this->persistTask($team, $type, 0, 5.0);
        $second = $this->persistTask($team, $type, 1, 3.0);

        $before = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $sprint = $this->service()->start((int) $team->getId(), [(int) $second->getId() => 3.0, (int) $first->getId() => 2.0], false);
        $after = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        self::assertNotNull($sprint->getId());
        self::assertSame($team->getId(), $sprint->getTeam()->getId());
        self::assertSame(1, $sprint->getNumber());
        self::assertSame('Sprint 1 - '.$team->getName(), $sprint->getName());
        self::assertTrue($sprint->isActive());
        self::assertGreaterThanOrEqual($before, $sprint->getStartedAt());
        self::assertLessThanOrEqual($after, $sprint->getStartedAt());

        $em = $this->entityManager();
        $em->clear();
        $reloaded = $em->find(Sprint::class, $sprint->getId());
        self::assertNotNull($reloaded);
        self::assertSame('Sprint 1 - '.$team->getName(), $reloaded->getName());
        self::assertEquals($sprint->getStartedAt(), $reloaded->getStartedAt());

        $occurrences = $this->occurrences()->findBySprint($reloaded);
        self::assertCount(2, $occurrences);
        $byTask = [];
        foreach ($occurrences as $occurrence) {
            $byTask[$occurrence->getTask()->getId()] = $occurrence;
        }
        self::assertEqualsCanonicalizing([$first->getId(), $second->getId()], array_keys($byTask));

        $partial = $byTask[$first->getId()];
        self::assertFalse($partial->isAddedAfterStart());
        self::assertSame(2.0, $partial->getPlannedStoryPoints());
        self::assertSame(5.0, $partial->getInitialTotalStoryPoints());
        self::assertSame(ExpectedStatus::InProgress, $partial->getExpectedStatus());
        self::assertSame(TaskStatus::ToDo, $partial->getStatusAtStart());
        self::assertSame($type->getId(), $partial->getTypeAtEntry()->getId());

        $full = $byTask[$second->getId()];
        self::assertSame(3.0, $full->getPlannedStoryPoints());
        self::assertSame(3.0, $full->getInitialTotalStoryPoints());
        self::assertSame(ExpectedStatus::Done, $full->getExpectedStatus());
    }

    public function testTheNumberIsIncrementedPerTeam(): void
    {
        [$team, $type] = $this->newTeam(false);
        [$otherTeam, $otherType] = $this->newTeam(false);
        $this->persistSprint($team, 1, true);
        $this->persistSprint($team, 2, true);
        $task = $this->persistTask($team, $type, 0, 3.0);
        $otherTask = $this->persistTask($otherTeam, $otherType, 0, 3.0);

        $sprint = $this->service()->start((int) $team->getId(), [(int) $task->getId() => 3.0], false);
        $otherSprint = $this->service()->start((int) $otherTeam->getId(), [(int) $otherTask->getId() => 3.0], false);

        self::assertSame(3, $sprint->getNumber());
        self::assertSame('Sprint 3 - '.$team->getName(), $sprint->getName());
        self::assertSame(1, $otherSprint->getNumber());
        self::assertSame('Sprint 1 - '.$otherTeam->getName(), $otherSprint->getName());
    }

    public function testStatusIsKeptForTasksThatAlreadyTookPartInASprint(): void
    {
        [$team, $type] = $this->newTeam(false);
        $veteran = $this->persistTask($team, $type, 0, 5.0);
        $newcomer = $this->persistTask($team, $type, 1, 3.0);

        // The veteran took part in a closed sprint and stayed In progress; the newcomer never
        // took part in a sprint but is In progress anyway (legacy data).
        $em = $this->entityManager();
        $closed = $this->persistSprint($team, 1, true);
        $managedVeteran = $em->find(Task::class, $veteran->getId());
        $managedNewcomer = $em->find(Task::class, $newcomer->getId());
        $managedClosed = $em->find(Sprint::class, $closed->getId());
        self::assertNotNull($managedVeteran);
        self::assertNotNull($managedNewcomer);
        self::assertNotNull($managedClosed);
        $em->persist(SprintOccurrence::planned($managedClosed, $managedVeteran, 5.0));
        $managedVeteran->moveToStatus(TaskStatus::InProgress);
        $managedNewcomer->moveToStatus(TaskStatus::InProgress);
        $em->flush();

        $sprint = $this->service()->start((int) $team->getId(), [(int) $veteran->getId() => 2.0, (int) $newcomer->getId() => 3.0], false);

        $em = $this->entityManager();
        $em->clear();
        self::assertSame(TaskStatus::InProgress, $em->find(Task::class, $veteran->getId())?->getStatus());
        self::assertSame(TaskStatus::ToDo, $em->find(Task::class, $newcomer->getId())?->getStatus());

        $reloaded = $em->find(Sprint::class, $sprint->getId());
        self::assertNotNull($reloaded);
        $statusAtStart = [];
        foreach ($this->occurrences()->findBySprint($reloaded) as $occurrence) {
            $statusAtStart[$occurrence->getTask()->getId()] = $occurrence->getStatusAtStart();
        }
        self::assertSame(TaskStatus::InProgress, $statusAtStart[$veteran->getId()]);
        self::assertSame(TaskStatus::ToDo, $statusAtStart[$newcomer->getId()]);
    }

    public function testATeamCannotHaveTwoActiveSprints(): void
    {
        [$team, $type] = $this->newTeam(false);
        $first = $this->persistTask($team, $type, 0, 3.0);
        $second = $this->persistTask($team, $type, 1, 3.0);
        $this->service()->start((int) $team->getId(), [(int) $first->getId() => 3.0], false);

        try {
            $this->service()->start((int) $team->getId(), [(int) $second->getId() => 3.0], false);
            self::fail('A second active sprint must be refused.');
        } catch (TeamHasActiveSprintException) {
        }

        self::assertSame(1, $this->countSprints($team));
        self::assertFalse($this->occurrences()->hasParticipatedInASprint($this->reloadTask($second)));
    }

    public function testARefusedValidationWritesNothing(): void
    {
        [$team, $type] = $this->newTeam(false);
        $estimated = $this->persistTask($team, $type, 0, 3.0);
        $unestimated = $this->persistTask($team, $type, 1, null);
        $blocked = $this->persistTask($team, $type, 2, 3.0);
        $em = $this->entityManager();
        $task = $em->find(Task::class, $blocked->getId());
        $developer = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($task);
        self::assertNotNull($developer);
        $em->persist($task->block($developer, 'Waiting'));
        $em->flush();

        $cases = [
            'warning not confirmed' => [[(int) $estimated->getId() => 3.0, (int) $unestimated->getId() => null], false],
            'not ready for work' => [[(int) $estimated->getId() => 3.0, (int) $blocked->getId() => 3.0], true],
            'planned exceeds the estimate' => [[(int) $estimated->getId() => 4.0], true],
        ];
        foreach ($cases as $label => [$planned, $confirm]) {
            try {
                $this->service()->start((int) $team->getId(), $planned, $confirm);
                self::fail('Expected a refused start: '.$label);
            } catch (SprintStartRefusedException) {
            }
        }

        self::assertSame(0, $this->countSprints($team));
        self::assertFalse($this->occurrences()->hasParticipatedInASprint($this->reloadTask($estimated)));

        // Confirmed: the task without story points allowed by the rules enters.
        $sprint = $this->service()->start((int) $team->getId(), [(int) $estimated->getId() => 3.0, (int) $unestimated->getId() => null], true);
        self::assertCount(2, $this->occurrences()->findBySprint($sprint));
    }

    public function testValidationErrorsArePropagated(): void
    {
        [$team, $type] = $this->newTeam(false);
        $task = $this->persistTask($team, $type, 0, 3.0);
        [$otherTeam, $otherType] = $this->newTeam(false);
        $foreign = $this->persistTask($otherTeam, $otherType, 0, 3.0);

        $this->assertThrows(InvalidSprintTeamException::class, fn () => $this->service()->start(999999999, [(int) $task->getId() => 3.0], false));
        $this->assertThrows(EmptySprintSelectionException::class, fn () => $this->service()->start((int) $team->getId(), [], false));
        $this->assertThrows(InvalidSprintStartTaskException::class, fn () => $this->service()->start((int) $team->getId(), [(int) $foreign->getId() => 3.0], false));

        $em = $this->entityManager();
        $em->find(Team::class, $team->getId())?->archive();
        $em->flush();
        $this->assertThrows(InvalidSprintTeamException::class, fn () => $this->service()->start((int) $team->getId(), [(int) $task->getId() => 3.0], false));

        self::assertSame(0, $this->countSprints($team));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param class-string<\Throwable> $class
     */
    private function assertThrows(string $class, callable $call): void
    {
        try {
            $call();
        } catch (\Throwable $e) {
            self::assertInstanceOf($class, $e);

            return;
        }
        self::fail('Expected '.$class);
    }

    private function service(): SprintStart
    {
        /** @var SprintStart */
        return static::getContainer()->get('test.'.SprintStart::class);
    }

    private function occurrences(): SprintOccurrenceRepository
    {
        /** @var SprintOccurrenceRepository */
        return static::getContainer()->get(SprintOccurrenceRepository::class);
    }

    private function countSprints(Team $team): int
    {
        return $this->entityManager()->getRepository(Sprint::class)->count(['team' => $team->getId()]);
    }

    private function reloadTask(Task $task): Task
    {
        $reloaded = $this->entityManager()->find(Task::class, $task->getId());
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    /**
     * @return array{Team, TaskType}
     */
    private function newTeam(bool $storyPointsRequired): array
    {
        $em = $this->entityManager();
        $team = new Team('Start team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Start type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired($storyPointsRequired);
        $em->persist($team);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

        return [$team, $type];
    }

    private function persistSprint(Team $team, int $number, bool $closed): Sprint
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        self::assertNotNull($team);
        $sprint = new Sprint($team, $number, 'Sprint '.$number.' - '.$team->getName(), new \DateTimeImmutable('-'.(10 - $number).' days'));
        if ($closed) {
            $sprint->close(new \DateTimeImmutable('-'.(9 - $number).' days'));
        }
        $em->persist($sprint);
        $em->flush();

        return $sprint;
    }

    private function persistTask(Team $team, TaskType $type, int $position, ?float $storyPoints): Task
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        $type = $em->find(TaskType::class, $type->getId());
        $creator = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($team);
        self::assertNotNull($type);
        self::assertNotNull($creator);
        $project = new Project('Start project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task('Start task '.$position, $project, $team, $type, $creator);
        $task->setBacklogPosition($position);
        $task->setStoryPoints($storyPoints);
        $em->persist($project);
        $em->persist($task);
        $em->flush();

        return $task;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
