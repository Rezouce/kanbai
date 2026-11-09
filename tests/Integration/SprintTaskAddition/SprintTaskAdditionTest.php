<?php

namespace App\Tests\Integration\SprintTaskAddition;

use App\Domain\Sprint\Exception\InvalidSprintStartTaskException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\NoActiveSprintException;
use App\Domain\Sprint\Exception\SprintTaskAdditionRefusedException;
use App\Domain\Sprint\ExpectedStatus;
use App\Domain\Sprint\SprintTaskAdditionViolation;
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
use App\Service\Sprint\SprintTaskAddition;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 051: App\Service\Sprint\SprintTaskAddition, adding a task to the active sprint of a team.
 *
 * Contract:
 * - add(int $teamId, int $taskId): SprintOccurrence, the persisted (flushed) occurrence.
 *   Runs in its own transaction and locks the team row first (TeamRepository::lockByIds()), then
 *   the task (FOR UPDATE), then the (team, type) rules (FOR SHARE); everything is read again at
 *   that moment. Writes everything or nothing; on business errors the entity manager stays open.
 * - Errors: InvalidSprintTeamException (unknown or archived team),
 *   App\Domain\Sprint\Exception\NoActiveSprintException (the team has no active sprint),
 *   InvalidSprintStartTaskException (task unknown, of another team, Done or archived: not in the
 *   backlog of the team), App\Domain\Sprint\Exception\SprintTaskAdditionRefusedException with a
 *   public readonly SprintTaskAdditionViolation $violation (App\Domain\Sprint\SprintTaskAdditionRule:
 *   already in the sprint, blocked, not Ready for work, missing story points required by the
 *   type/team rules).
 * - The occurrence is SprintOccurrence::addedDuringSprint(): addedAfterStart true (Not planned),
 *   expected status NotPlanned, status at start = the status it enters with (TASK 122), no planned story points, initial total =
 *   the task estimate. The planned occurrences of the sprint are untouched.
 * - A task that never took part in a sprint enters in To do; a task that already did keeps its
 *   current status. The backlog position is unchanged.
 */
final class SprintTaskAdditionTest extends KernelTestCase
{
    private string $suffix;
    private Developer $alice;
    private Developer $bob;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->suffix = bin2hex(random_bytes(4));
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);
        $this->alice = $registration->register('alice-'.$this->suffix.'@example.com', 'Alice', 'S3cret-password!');
        $this->bob = $registration->register('bob-'.$this->suffix.'@example.com', 'Bob', 'S3cret-password!');
    }

    public function testAddsANewTaskAsNotPlannedInToDo(): void
    {
        [$team, $type] = $this->newTeam(true, 0);
        $sprint = $this->persistSprint($team, 1, false);
        $planned = $this->persistTask($team, $type, 0, 2.0);
        $this->persistPlanned($sprint, $planned, 2.0);
        $task = $this->persistTask($team, $type, 5, 3.0, TaskStatus::InProgress);

        $before = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $occurrence = $this->service()->add((int) $team->getId(), (int) $task->getId());
        $after = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        self::assertNotNull($occurrence->getId());
        self::assertSame($sprint->getId(), $occurrence->getSprint()->getId());
        self::assertGreaterThanOrEqual($before, $occurrence->getAddedAt());
        self::assertLessThanOrEqual($after, $occurrence->getAddedAt());

        $em = $this->entityManager();
        $em->clear();
        $reloadedSprint = $em->find(Sprint::class, $sprint->getId());
        self::assertNotNull($reloadedSprint);

        $notPlanned = $this->occurrences()->findNotPlanned($reloadedSprint);
        self::assertCount(1, $notPlanned);
        $added = $notPlanned[0];
        self::assertSame($task->getId(), $added->getTask()->getId());
        self::assertTrue($added->isAddedAfterStart());
        self::assertSame(ExpectedStatus::NotPlanned, $added->getExpectedStatus());
        self::assertSame(TaskStatus::ToDo, $added->getStatusAtStart());
        self::assertNull($added->getPlannedStoryPoints());
        self::assertSame(3.0, $added->getInitialTotalStoryPoints());
        self::assertSame($type->getId(), $added->getTypeAtEntry()->getId());

        $all = $this->occurrences()->findBySprint($reloadedSprint);
        self::assertCount(2, $all);
        $first = $all[0];
        self::assertSame($planned->getId(), $first->getTask()->getId());
        self::assertFalse($first->isAddedAfterStart());
        self::assertSame(2.0, $first->getPlannedStoryPoints());

        $reloaded = $this->reloadTask($task);
        self::assertSame(TaskStatus::ToDo, $reloaded->getStatus());
        self::assertSame(5, $reloaded->getBacklogPosition());
        self::assertTrue($this->occurrences()->isInActiveSprint($reloaded));
    }

    public function testTheStatusIsKeptForATaskThatAlreadyTookPartInASprint(): void
    {
        [$team, $type] = $this->newTeam(false, 0);
        $closed = $this->persistSprint($team, 1, true);
        $task = $this->persistTask($team, $type, 0, 5.0, TaskStatus::InProgress);
        $this->persistPlanned($closed, $task, 5.0);
        $sprint = $this->persistSprint($team, 2, false);

        $occurrence = $this->service()->add((int) $team->getId(), (int) $task->getId());

        self::assertSame($sprint->getId(), $occurrence->getSprint()->getId());
        $this->entityManager()->clear();
        self::assertSame(TaskStatus::InProgress, $this->reloadTask($task)->getStatus());
        self::assertCount(2, $this->occurrences()->findByTask($this->reloadTask($task)));
    }

    public function testATaskWithoutStoryPointsMayBeAddedWhenTheRulesAllowIt(): void
    {
        [$team, $type] = $this->newTeam(false, 0);
        $this->persistSprint($team, 1, false);
        $task = $this->persistTask($team, $type, 0, null);

        $occurrence = $this->service()->add((int) $team->getId(), (int) $task->getId());

        self::assertTrue($occurrence->isAddedAfterStart());
        self::assertNull($occurrence->getInitialTotalStoryPoints());
    }

    public function testStoryPointsAreRequiredWhenTheRulesSaySo(): void
    {
        [$team, $type] = $this->newTeam(true, 0);
        $sprint = $this->persistSprint($team, 1, false);
        $task = $this->persistTask($team, $type, 0, null);

        $this->assertRefused(SprintTaskAdditionViolation::MissingRequiredStoryPoints, $team, $task);
        $this->assertNothingAdded($sprint, $task);
    }

    public function testTheApprovalsThresholdOfTheRulesApplies(): void
    {
        [$team, $type] = $this->newTeam(false, 1);
        $sprint = $this->persistSprint($team, 1, false);
        $task = $this->persistTask($team, $type, 0, 2.0);

        $this->assertRefused(SprintTaskAdditionViolation::NotReadyForWork, $team, $task);
        $this->assertNothingAdded($sprint, $task);

        $em = $this->entityManager();
        $reloaded = $this->reloadTask($task);
        $bob = $em->find(Developer::class, $this->bob->getId());
        self::assertNotNull($bob);
        $reloaded->approve($bob);
        $em->flush();

        $occurrence = $this->service()->add((int) $team->getId(), (int) $task->getId());
        self::assertTrue($occurrence->isAddedAfterStart());
    }

    public function testABlockedTaskCannotBeAdded(): void
    {
        [$team, $type] = $this->newTeam(false, 0);
        $sprint = $this->persistSprint($team, 1, false);
        $task = $this->persistTask($team, $type, 0, 2.0);
        $em = $this->entityManager();
        $alice = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($alice);
        $em->persist($this->reloadTask($task)->block($alice, 'Waiting for the API'));
        $em->flush();

        $this->assertRefused(SprintTaskAdditionViolation::Blocked, $team, $task);
        $this->assertNothingAdded($sprint, $task);
    }

    public function testATaskAlreadyInTheSprintCannotBeAddedAgain(): void
    {
        [$team, $type] = $this->newTeam(false, 0);
        $sprint = $this->persistSprint($team, 1, false);
        $task = $this->persistTask($team, $type, 0, 2.0);
        $this->persistPlanned($sprint, $task, 2.0);

        $this->assertRefused(SprintTaskAdditionViolation::AlreadyInSprint, $team, $task);

        $this->service()->add((int) $team->getId(), (int) $this->persistTask($team, $type, 1, 1.0)->getId());
        $this->assertRefused(SprintTaskAdditionViolation::AlreadyInSprint, $team, $task);
        $this->entityManager()->clear();
        $reloadedSprint = $this->entityManager()->find(Sprint::class, $sprint->getId());
        self::assertNotNull($reloadedSprint);
        self::assertCount(2, $this->occurrences()->findBySprint($reloadedSprint));
    }

    public function testTheTeamMustHaveAnActiveSprint(): void
    {
        [$team, $type] = $this->newTeam(false, 0);
        $this->persistSprint($team, 1, true);
        $task = $this->persistTask($team, $type, 0, 2.0);

        $this->assertThrows(NoActiveSprintException::class, fn () => $this->service()->add((int) $team->getId(), (int) $task->getId()));
        self::assertFalse($this->occurrences()->hasParticipatedInASprint($this->reloadTask($task)));
    }

    public function testTeamAndTaskErrors(): void
    {
        [$team, $type] = $this->newTeam(false, 0);
        $this->persistSprint($team, 1, false);
        [$otherTeam, $otherType] = $this->newTeam(false, 0);
        $this->persistSprint($otherTeam, 1, false);
        $foreign = $this->persistTask($otherTeam, $otherType, 0, 2.0);

        $done = $this->persistTask($team, $type, 1, 2.0, TaskStatus::Done);
        $archived = $this->persistTask($team, $type, 2, 2.0);
        $em = $this->entityManager();
        $this->reloadTask($archived)->archive();
        $em->flush();

        $service = $this->service();
        $this->assertThrows(InvalidSprintTeamException::class, fn () => $service->add(999999999, (int) $done->getId()));
        $this->assertThrows(InvalidSprintStartTaskException::class, fn () => $service->add((int) $team->getId(), 999999999));
        $this->assertThrows(InvalidSprintStartTaskException::class, fn () => $service->add((int) $team->getId(), (int) $foreign->getId()));
        $this->assertThrows(InvalidSprintStartTaskException::class, fn () => $service->add((int) $team->getId(), (int) $done->getId()));
        $this->assertThrows(InvalidSprintStartTaskException::class, fn () => $service->add((int) $team->getId(), (int) $archived->getId()));

        $archivedTeam = $em->find(Team::class, $otherTeam->getId());
        self::assertNotNull($archivedTeam);
        $archivedTeam->archive();
        $em->flush();
        $this->assertThrows(InvalidSprintTeamException::class, fn () => $service->add((int) $otherTeam->getId(), (int) $foreign->getId()));

        self::assertTrue($em->isOpen());
        self::assertFalse($this->occurrences()->hasParticipatedInASprint($this->reloadTask($foreign)));
    }

    private function assertRefused(SprintTaskAdditionViolation $violation, Team $team, Task $task): void
    {
        try {
            $this->service()->add((int) $team->getId(), (int) $task->getId());
        } catch (SprintTaskAdditionRefusedException $e) {
            self::assertSame($violation, $e->violation);
            self::assertTrue($this->entityManager()->isOpen());

            return;
        }
        self::fail('Expected a refused addition: '.$violation->value);
    }

    private function assertNothingAdded(Sprint $sprint, Task $task): void
    {
        $em = $this->entityManager();
        $em->clear();
        $reloadedSprint = $em->find(Sprint::class, $sprint->getId());
        self::assertNotNull($reloadedSprint);
        self::assertSame([], $this->occurrences()->findNotPlanned($reloadedSprint));
        self::assertFalse($this->occurrences()->isInActiveSprint($this->reloadTask($task)));
    }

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

    private function service(): SprintTaskAddition
    {
        /** @var SprintTaskAddition */
        return static::getContainer()->get('test.'.SprintTaskAddition::class);
    }

    private function occurrences(): SprintOccurrenceRepository
    {
        /** @var SprintOccurrenceRepository */
        return static::getContainer()->get(SprintOccurrenceRepository::class);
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
    private function newTeam(bool $storyPointsRequired, int $requiredApprovals): array
    {
        $em = $this->entityManager();
        $team = new Team('Add team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Add type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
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

    private function persistPlanned(Sprint $sprint, Task $task, ?float $planned): void
    {
        $em = $this->entityManager();
        $sprint = $em->find(Sprint::class, $sprint->getId());
        self::assertNotNull($sprint);
        $em->persist(SprintOccurrence::planned($sprint, $this->reloadTask($task), $planned));
        $em->flush();
    }

    private function persistTask(Team $team, TaskType $type, int $position, ?float $storyPoints, TaskStatus $status = TaskStatus::ToDo): Task
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        $type = $em->find(TaskType::class, $type->getId());
        $creator = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($team);
        self::assertNotNull($type);
        self::assertNotNull($creator);
        $project = new Project('Add project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task('Add task '.$position, $project, $team, $type, $creator);
        $task->setBacklogPosition($position);
        $task->setStoryPoints($storyPoints);
        $task->moveToStatus($status);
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
