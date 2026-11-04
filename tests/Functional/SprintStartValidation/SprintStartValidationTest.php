<?php

namespace App\Tests\Functional\SprintStartValidation;

use App\Domain\Sprint\SprintStartViolation;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Sprint\SprintStartValidation;
use App\Service\Sprint\SprintStartValidationItem;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 049: App\Service\Sprint\SprintStartValidation, the checks run at the real start of a
 * sprint (reused by TASK 050 inside its own transaction, just before creating the sprint).
 *
 * Contract:
 * - validate(int $teamId, array<int, ?float> $plannedByTaskId, bool $confirmMissingStoryPoints): SprintStartValidationResult
 *   $plannedByTaskId: the selected tasks (task id => planned story points, null = empty).
 *   Must run inside an active transaction (\LogicException otherwise): it locks the team row
 *   first (TeamRepository::lockByIds()), then the tasks, then the type rules, and reads the
 *   state at that moment (rules, Ready for work, estimates).
 * - Errors: InvalidSprintTeamException (unknown or archived team), TeamHasActiveSprintException,
 *   EmptySprintSelectionException (no task), InvalidSprintStartTaskException (a task not in the
 *   backlog of the team: unknown, other team, Done, archived), all in App\Domain\Sprint\Exception.
 * - SprintStartValidationResult: public "team" (Team), "items" (list<SprintStartValidationItem>,
 *   backlog order), "confirmed" (bool); missingStoryPointsWarning(): bool,
 *   missingStoryPointsTaskIds(): list<int>, excludedTaskIds(): list<int>, canStart(): bool.
 * - SprintStartValidationItem: public task, estimatedStoryPoints, plannedStoryPoints,
 *   storyPointsRequired, readyForWork, missingStoryPoints, violation (?SprintStartViolation),
 *   plannedViolation (?PlannedStoryPointsViolation).
 */
final class SprintStartValidationTest extends KernelTestCase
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

    public function testItMustRunInsideATransaction(): void
    {
        [$team, $type] = $this->newTeam(false);
        $task = $this->persistTask($team, $type, 0, 3.0);

        $this->expectException(\LogicException::class);
        $this->service()->validate((int) $team->getId(), [(int) $task->getId() => 3.0], false);
    }

    public function testTheResultInsideATransaction(): void
    {
        [$team, $type] = $this->newTeam(false);
        $first = $this->persistTask($team, $type, 0, null);
        $second = $this->persistTask($team, $type, 1, 2.0);

        $result = $this->entityManager()->wrapInTransaction(fn () => $this->service()->validate(
            (int) $team->getId(),
            [(int) $second->getId() => 2.0, (int) $first->getId() => null],
            false,
        ));

        self::assertSame($team->getId(), $result->team->getId());
        self::assertSame([$first->getId(), $second->getId()], array_map(static fn (SprintStartValidationItem $item): ?int => $item->task->getId(), $result->items));
        self::assertTrue($result->items[0]->missingStoryPoints);
        self::assertFalse($result->items[0]->storyPointsRequired);
        self::assertTrue($result->items[0]->readyForWork);
        self::assertNull($result->items[0]->violation);
        self::assertTrue($result->missingStoryPointsWarning());
        self::assertSame([$first->getId()], $result->missingStoryPointsTaskIds());
        self::assertSame([], $result->excludedTaskIds());
        self::assertFalse($result->confirmed);
        self::assertFalse($result->canStart());
    }

    public function testTheStateAtTheMomentOfTheStartIsUsed(): void
    {
        [$team, $type, $association] = $this->newTeam(false);
        $task = $this->persistTask($team, $type, 0, null);
        $em = $this->entityManager();

        $before = $em->wrapInTransaction(fn () => $this->service()->validate((int) $team->getId(), [(int) $task->getId() => null], true));
        self::assertTrue($before->canStart());

        $association->changeStoryPointsRequired(true);
        $em->flush();

        $after = $em->wrapInTransaction(fn () => $this->service()->validate((int) $team->getId(), [(int) $task->getId() => null], true));
        self::assertSame(SprintStartViolation::MissingRequiredStoryPoints, $after->items[0]->violation);
        self::assertSame([$task->getId()], $after->excludedTaskIds());
        self::assertFalse($after->canStart());
    }

    // ---------------------------------------------------------------- helpers

    private function service(): SprintStartValidation
    {
        /** @var SprintStartValidation */
        return static::getContainer()->get('test.'.SprintStartValidation::class);
    }

    /**
     * @return array{Team, TaskType, TeamTaskType}
     */
    private function newTeam(bool $storyPointsRequired): array
    {
        $em = $this->entityManager();
        $team = new Team('Start service team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Start service type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired($storyPointsRequired);
        $em->persist($team);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

        return [$team, $type, $association];
    }

    private function persistTask(Team $team, TaskType $type, int $position, ?float $storyPoints): Task
    {
        $em = $this->entityManager();
        $project = new Project('Start service project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task('Start service task '.$position, $project, $team, $type, $this->alice);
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
