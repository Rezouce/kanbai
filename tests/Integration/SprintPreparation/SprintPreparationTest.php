<?php

namespace App\Tests\Integration\SprintPreparation;

use App\Domain\Sprint\Exception\EmptySprintSelectionException;
use App\Domain\Sprint\Exception\InvalidSprintSelectionBoundException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\TeamHasActiveSprintException;
use App\Domain\Sprint\PlannedStoryPointsViolation;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Sprint\SprintPreparation;
use App\Service\Sprint\SprintPreparationItem;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 046: the preparation step of a sprint to start (App\Service\Sprint\SprintPreparation),
 * read only.
 *
 * Contract: prepare(int $teamId, int $boundTaskId, array<int, ?float> $plannedByTaskId): SprintPreparationResult
 * - The selected tasks are those of App\Service\Sprint\SprintTaskSelection::select() (same
 *   exceptions: InvalidSprintTeamException, TeamHasActiveSprintException,
 *   InvalidSprintSelectionBoundException, EmptySprintSelectionException), in backlog order.
 * - $plannedByTaskId: the values already entered (task id => planned story points, null = empty).
 *   A selected task without an entry is prefilled with its estimated story points; an entry with
 *   null stays empty. Entries of tasks not selected are ignored (kept by the client on return).
 * - Each value is checked by App\Domain\Sprint\PlannedStoryPoints::check() against the estimate
 *   and the "story points required" rule of the (team, type) association.
 * - SprintPreparationResult (App\Service\Sprint, readonly): public list<SprintPreparationItem> $items,
 *   public float $totalPlannedStoryPoints (PlannedStoryPoints::total() of the items), isValid(): bool
 *   (no item has a violation).
 * - SprintPreparationItem (App\Service\Sprint, readonly): public Task $task,
 *   public ?float $estimatedStoryPoints, public ?float $plannedStoryPoints,
 *   public bool $storyPointsRequired, public ?PlannedStoryPointsViolation $violation.
 * - Nothing is written (the task estimate is never changed).
 */
final class SprintPreparationTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private SprintPreparation $preparation;
    private string $suffix;
    private Developer $creator;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->preparation = self::getContainer()->get(SprintPreparation::class);
        $this->suffix = bin2hex(random_bytes(4));
        $this->creator = $this->persistDeveloper('creator');
    }

    public function testEachSelectedTaskIsListedInBacklogOrder(): void
    {
        [$team, $ready, $notReady] = $this->newTeam();
        $first = $this->persistTask($team, $ready, 0, 3.0);
        $second = $this->persistTask($team, $ready, 1, 2.0);
        $this->persistTask($team, $notReady, 2, 1.0);
        $bound = $this->persistTask($team, $ready, 3, 1.0);

        $result = $this->preparation->prepare($team->getId(), $bound->getId(), []);

        self::assertSame([$first->getId(), $second->getId()], array_map(
            static fn (SprintPreparationItem $item): ?int => $item->task->getId(),
            $result->items,
        ));
    }

    public function testThePlannedValuesArePrefilledWithTheEstimate(): void
    {
        [$team, $ready] = $this->newTeam();
        $first = $this->persistTask($team, $ready, 0, 3.0);
        $second = $this->persistTask($team, $ready, 1, 1 / 3);

        $result = $this->preparation->prepare($team->getId(), $second->getId(), []);

        self::assertSame(3.0, $result->items[0]->estimatedStoryPoints);
        self::assertSame(3.0, $result->items[0]->plannedStoryPoints);
        self::assertSame(1 / 3, $result->items[1]->estimatedStoryPoints);
        self::assertSame(1 / 3, $result->items[1]->plannedStoryPoints);
        self::assertNull($result->items[0]->violation);
        self::assertTrue($result->isValid());
        self::assertEqualsWithDelta(3.0 + 1 / 3, $result->totalPlannedStoryPoints, 1e-9);
        self::assertSame($first->getId(), $result->items[0]->task->getId());
    }

    public function testTheEnteredValuesAreKept(): void
    {
        [$team, $ready] = $this->newTeam();
        $first = $this->persistTask($team, $ready, 0, 3.0);
        $second = $this->persistTask($team, $ready, 1, 5.0);

        $result = $this->preparation->prepare($team->getId(), $second->getId(), [$second->getId() => 2.5]);

        self::assertSame(3.0, $result->items[0]->plannedStoryPoints);
        self::assertSame(2.5, $result->items[1]->plannedStoryPoints);
        self::assertSame(5.0, $result->items[1]->estimatedStoryPoints);
        self::assertEqualsWithDelta(5.5, $result->totalPlannedStoryPoints, 1e-9);
        self::assertTrue($result->isValid());

        $this->entityManager->clear();
        self::assertSame(5.0, $this->entityManager->find(Task::class, $second->getId())?->getStoryPoints());
        self::assertSame(3.0, $this->entityManager->find(Task::class, $first->getId())?->getStoryPoints());
    }

    public function testEntriesOfTasksNotSelectedAreIgnored(): void
    {
        [$team, $ready] = $this->newTeam();
        $first = $this->persistTask($team, $ready, 0, 3.0);
        $below = $this->persistTask($team, $ready, 1, 5.0);

        $result = $this->preparation->prepare($team->getId(), $first->getId(), [$below->getId() => 4.0, 999999999 => 1.0]);

        self::assertCount(1, $result->items);
        self::assertEqualsWithDelta(3.0, $result->totalPlannedStoryPoints, 1e-9);
    }

    public function testAnEmptyValueIsAcceptedWhenTheRulesAllowIt(): void
    {
        [$team, $ready] = $this->newTeam(storyPointsRequired: false);
        $withEstimate = $this->persistTask($team, $ready, 0, 3.0);
        $withoutEstimate = $this->persistTask($team, $ready, 1, null);

        $result = $this->preparation->prepare($team->getId(), $withoutEstimate->getId(), [$withEstimate->getId() => null]);

        self::assertFalse($result->items[0]->storyPointsRequired);
        self::assertNull($result->items[0]->plannedStoryPoints);
        self::assertNull($result->items[0]->violation);
        self::assertNull($result->items[1]->estimatedStoryPoints);
        self::assertNull($result->items[1]->plannedStoryPoints);
        self::assertNull($result->items[1]->violation);
        self::assertTrue($result->isValid());
        self::assertSame(0.0, $result->totalPlannedStoryPoints);
    }

    public function testAnEmptyValueIsRefusedWhenStoryPointsAreRequired(): void
    {
        [$team, $ready] = $this->newTeam(storyPointsRequired: true);
        $withEstimate = $this->persistTask($team, $ready, 0, 3.0);
        $withoutEstimate = $this->persistTask($team, $ready, 1, null);

        $result = $this->preparation->prepare($team->getId(), $withoutEstimate->getId(), [$withEstimate->getId() => null]);

        self::assertTrue($result->items[0]->storyPointsRequired);
        self::assertSame(PlannedStoryPointsViolation::Missing, $result->items[0]->violation);
        self::assertSame(PlannedStoryPointsViolation::Missing, $result->items[1]->violation);
        self::assertFalse($result->isValid());
    }

    public function testTheRuleOfEachTypeApplies(): void
    {
        $team = new Team('Preparation team '.$this->suffix);
        $this->entityManager->persist($team);
        $required = $this->newType($team, 0, true);
        $optional = $this->newType($team, 0, false);
        $first = $this->persistTask($team, $required, 0, 2.0);
        $second = $this->persistTask($team, $optional, 1, 2.0);

        $result = $this->preparation->prepare($team->getId(), $second->getId(), [$first->getId() => null, $second->getId() => null]);

        self::assertSame(PlannedStoryPointsViolation::Missing, $result->items[0]->violation);
        self::assertNull($result->items[1]->violation);
    }

    public function testANegativeValueIsRefused(): void
    {
        [$team, $ready] = $this->newTeam();
        $task = $this->persistTask($team, $ready, 0, 3.0);

        $result = $this->preparation->prepare($team->getId(), $task->getId(), [$task->getId() => -1.0]);

        self::assertSame(-1.0, $result->items[0]->plannedStoryPoints);
        self::assertSame(PlannedStoryPointsViolation::Negative, $result->items[0]->violation);
        self::assertFalse($result->isValid());
    }

    public function testAValueAboveTheEstimateIsRefused(): void
    {
        [$team, $ready] = $this->newTeam();
        $first = $this->persistTask($team, $ready, 0, 3.0);
        $second = $this->persistTask($team, $ready, 1, 3.0);

        $result = $this->preparation->prepare($team->getId(), $second->getId(), [$first->getId() => 3.5]);

        self::assertSame(PlannedStoryPointsViolation::ExceedsEstimate, $result->items[0]->violation);
        self::assertNull($result->items[1]->violation);
        self::assertFalse($result->isValid());
    }

    public function testTheSelectionErrorsAreThoseOfTheTaskSelection(): void
    {
        [$team, $ready, $notReady] = $this->newTeam();
        $this->persistTask($team, $notReady, 0, 1.0);
        $bound = $this->persistTask($team, $ready, 1, 1.0);

        try {
            $this->preparation->prepare($team->getId(), $bound->getId(), []);
            self::fail('An empty selection must be refused.');
        } catch (EmptySprintSelectionException) {
        }

        try {
            $this->preparation->prepare($team->getId(), 999999999, []);
            self::fail('A bound outside the backlog must be refused.');
        } catch (InvalidSprintSelectionBoundException) {
        }

        try {
            $this->preparation->prepare(999999999, $bound->getId(), []);
            self::fail('An unknown team must be refused.');
        } catch (InvalidSprintTeamException) {
        }

        $this->entityManager->persist(new Sprint($team, 1, 'Sprint 1 - '.$team->getName(), new \DateTimeImmutable('-1 day')));
        $this->entityManager->flush();
        $this->expectException(TeamHasActiveSprintException::class);
        $this->preparation->prepare($team->getId(), $bound->getId(), []);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * A team with a type always Ready for work and a type never ready (one approval required).
     *
     * @return array{Team, TaskType, TaskType}
     */
    private function newTeam(bool $storyPointsRequired = false): array
    {
        $team = new Team('Preparation team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $this->entityManager->persist($team);

        return [$team, $this->newType($team, 0, $storyPointsRequired), $this->newType($team, 1, false)];
    }

    private function newType(Team $team, int $requiredApprovals, bool $storyPointsRequired): TaskType
    {
        $type = new TaskType('Preparation type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $association->changeStoryPointsRequired($storyPointsRequired);
        $this->entityManager->persist($type);
        $this->entityManager->persist($association);
        $this->entityManager->flush();

        return $type;
    }

    private function persistTask(Team $team, TaskType $type, int $position, ?float $storyPoints): Task
    {
        $project = new Project('Preparation project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task('Preparation task '.$position, $project, $team, $type, $this->creator);
        $task->setBacklogPosition($position);
        $task->setStoryPoints($storyPoints);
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
}
