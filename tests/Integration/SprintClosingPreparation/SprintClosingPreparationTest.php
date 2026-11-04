<?php

namespace App\Tests\Integration\SprintClosingPreparation;

use App\Domain\Sprint\Exception\InvalidSprintClosingTaskException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\NoActiveSprintException;
use App\Domain\Sprint\SprintClosingViolation;
use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Sprint\SprintClosingPreparation;
use App\Service\Sprint\SprintClosingValidationItem;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 052: App\Service\Sprint\SprintClosingPreparation, reused by the API and, later, by the
 * closing itself (TASK 053/054) and the MCP.
 *
 * - prepare(int $teamId): SprintClosingPreparationResult {public Sprint $sprint, public list<SprintOccurrence> $occurrences}:
 *   the occurrences of the active sprint of the team only, in the order the tasks entered it.
 * - validate(int $teamId, array<int, array{done: ?float, remaining: ?float}> $entriesByTaskId): SprintClosingValidationResult
 *   {public Sprint $sprint, public list<SprintClosingValidationItem> $items, canClose(): bool}.
 *   Must run inside a transaction (\LogicException otherwise); locks the team row
 *   (TeamRepository::lockByIds()) then the task rows of the sprint (FOR UPDATE) and reads the
 *   current task status (Done or not) at that moment. Nothing is written.
 *   A task of the sprint without entry counts as both values empty.
 *   SprintClosingValidationItem {public SprintOccurrence $occurrence, public ?float $doneStoryPoints,
 *   public ?float $remainingStoryPoints, public ?float $revisedTotalStoryPoints,
 *   public list<SprintClosingViolation> $violations}, rules of App\Domain\Sprint\SprintClosingRule.
 *   canClose(): no item has a violation.
 * - Errors (both): InvalidSprintTeamException (unknown team), NoActiveSprintException. validate()
 *   only: App\Domain\Sprint\Exception\InvalidSprintClosingTaskException when an entry is for a
 *   task not in the active sprint of the team.
 */
final class SprintClosingPreparationTest extends KernelTestCase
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

    public function testPrepareListsTheOccurrencesOfTheActiveSprint(): void
    {
        [$team, $type] = $this->newTeam();
        $closed = $this->persistSprint($team, true, 1);
        $sprint = $this->persistSprint($team, false, 2);
        $first = $this->persistTask($team, $type, 0, 3.0, TaskStatus::InProgress);
        $second = $this->persistTask($team, $type, 1, null, TaskStatus::ToDo);
        $previous = $this->persistTask($team, $type, 2, 1.0, TaskStatus::InProgress);
        $this->persistTask($team, $type, 3, 1.0, TaskStatus::ToDo);
        $em = $this->entityManager();
        $em->persist(SprintOccurrence::planned($closed, $previous, 1.0));
        $em->persist(SprintOccurrence::planned($sprint, $first, 2.0));
        $em->flush();
        $em->persist(SprintOccurrence::addedDuringSprint($sprint, $second));
        $em->flush();

        $result = $this->service()->prepare((int) $team->getId());

        self::assertSame($sprint->getId(), $result->sprint->getId());
        self::assertSame(
            [$first->getId(), $second->getId()],
            array_map(static fn (SprintOccurrence $occurrence): ?int => $occurrence->getTask()->getId(), $result->occurrences),
        );
    }

    public function testValidateChecksEveryTaskOfTheSprint(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, false);
        $inProgress = $this->persistTask($team, $type, 0, 3.0, TaskStatus::InProgress);
        $done = $this->persistTask($team, $type, 1, 2.0, TaskStatus::Done);
        $missing = $this->persistTask($team, $type, 2, null, TaskStatus::ToDo);
        $em = $this->entityManager();
        $em->persist(SprintOccurrence::planned($sprint, $inProgress, 3.0));
        $em->persist(SprintOccurrence::planned($sprint, $done, 2.0));
        $em->persist(SprintOccurrence::planned($sprint, $missing, null));
        $em->flush();

        $result = $em->wrapInTransaction(fn () => $this->service()->validate((int) $team->getId(), [
            (int) $inProgress->getId() => ['done' => 4.0, 'remaining' => 1.5, 'comment' => 'Bigger than expected'],
            (int) $done->getId() => ['done' => 2.0, 'remaining' => 0.0],
        ]));

        self::assertFalse($result->canClose());
        $byTask = [];
        foreach ($result->items as $item) {
            self::assertInstanceOf(SprintClosingValidationItem::class, $item);
            $byTask[$item->occurrence->getTask()->getId()] = $item;
        }
        self::assertCount(3, $byTask);
        self::assertSame(5.5, $byTask[$inProgress->getId()]->revisedTotalStoryPoints);
        self::assertSame([], $byTask[$inProgress->getId()]->violations);
        self::assertSame(2.0, $byTask[$done->getId()]->revisedTotalStoryPoints);
        self::assertSame([], $byTask[$done->getId()]->violations);
        self::assertNull($byTask[$missing->getId()]->doneStoryPoints);
        self::assertSame([SprintClosingViolation::DoneStoryPointsRequired, SprintClosingViolation::RemainingStoryPointsRequired], $byTask[$missing->getId()]->violations);

        $result = $em->wrapInTransaction(fn () => $this->service()->validate((int) $team->getId(), [
            (int) $inProgress->getId() => ['done' => 0.0, 'remaining' => 1.0, 'comment' => 'Smaller than expected'],
            (int) $done->getId() => ['done' => 2.0, 'remaining' => null],
            (int) $missing->getId() => ['done' => 1.0, 'remaining' => 1.0, 'comment' => 'Not estimated'],
        ]));
        self::assertTrue($result->canClose());
        self::assertSame($sprint->getId(), $result->sprint->getId());
    }

    public function testErrors(): void
    {
        [$team, $type] = $this->newTeam();
        $em = $this->entityManager();

        try {
            $this->service()->prepare(999999999);
            self::fail('Unknown team accepted.');
        } catch (InvalidSprintTeamException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->service()->prepare((int) $team->getId());
            self::fail('Team without active sprint accepted.');
        } catch (NoActiveSprintException) {
            $this->addToAssertionCount(1);
        }

        $sprint = $this->persistSprint($team, false);
        $inSprint = $this->persistTask($team, $type, 0, 1.0, TaskStatus::InProgress);
        $backlog = $this->persistTask($team, $type, 1, 1.0, TaskStatus::ToDo);
        $em->persist(SprintOccurrence::planned($sprint, $inSprint, 1.0));
        $em->flush();

        try {
            $this->service()->validate((int) $team->getId(), []);
            self::fail('Validation outside a transaction accepted.');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        }

        try {
            $em->wrapInTransaction(fn () => $this->service()->validate((int) $team->getId(), [
                (int) $backlog->getId() => ['done' => 1.0, 'remaining' => 1.0],
            ]));
            self::fail('Task outside the sprint accepted.');
        } catch (InvalidSprintClosingTaskException) {
            $this->addToAssertionCount(1);
        }
    }

    private function service(): SprintClosingPreparation
    {
        /** @var SprintClosingPreparation */
        return static::getContainer()->get('test.'.SprintClosingPreparation::class);
    }

    /**
     * @return array{Team, TaskType}
     */
    private function newTeam(): array
    {
        $em = $this->entityManager();
        $team = new Team('Closing team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Closing type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired(false);
        $em->persist($team);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

        return [$team, $type];
    }

    private function persistSprint(Team $team, bool $closed, int $number = 1): Sprint
    {
        $sprint = new Sprint($team, $number, 'Sprint '.$number.' - '.$team->getName(), new \DateTimeImmutable('-'.(10 - $number).' days'));
        if ($closed) {
            $sprint->close(new \DateTimeImmutable('-'.(9 - $number).' days'));
        }
        $this->entityManager()->persist($sprint);
        $this->entityManager()->flush();

        return $sprint;
    }

    private function persistTask(Team $team, TaskType $type, int $position, ?float $storyPoints, TaskStatus $status): Task
    {
        $em = $this->entityManager();
        $project = new Project('Closing project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task('Closing task '.$position, $project, $team, $type, $this->alice);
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
