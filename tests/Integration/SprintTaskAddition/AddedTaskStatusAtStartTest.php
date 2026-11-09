<?php

namespace App\Tests\Integration\SprintTaskAddition;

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
use App\Service\Developer\DeveloperRegistration;
use App\Service\Sprint\SprintOccurrenceViewFactory;
use App\Service\Sprint\SprintTaskAddition;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 122: status at start of a task added while the sprint is running (TASK 051, 056, rule 14).
 *
 * Contract:
 * - SprintTaskAddition::add() records in the occurrence the status the task actually enters the
 *   sprint with: To do for a task that never took part in a sprint (it is moved to To do), its
 *   current status for a task that already did. The value is persisted.
 * - SprintOccurrenceViewFactory::occurrence() (closed sprint consultation, task history) returns it
 *   as "statusAtStart".
 * - The other fields of the occurrence are unchanged: addedAfterStart true, expectedStatus
 *   not_planned, no planned story points, initial total = the task estimate; statusAtEnd stays null
 *   until the closing, then holds the closing status while statusAtStart is kept.
 */
final class AddedTaskStatusAtStartTest extends KernelTestCase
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

    public function testATaskThatNeverTookPartInASprintEntersInToDo(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, 1, false);
        $task = $this->persistTask($team, $type, 3.0, TaskStatus::InProgress);

        $occurrence = $this->service()->add((int) $team->getId(), (int) $task->getId());

        self::assertSame(TaskStatus::ToDo, $occurrence->getStatusAtStart());

        $reloaded = $this->reloadOccurrence($occurrence);
        self::assertSame($sprint->getId(), $reloaded->getSprint()->getId());
        self::assertSame(TaskStatus::ToDo, $reloaded->getStatusAtStart());
        self::assertSame(TaskStatus::ToDo, $reloaded->getTask()->getStatus());
        $this->assertOtherFieldsOfANotPlannedOccurrence($reloaded, 3.0, $type);
        self::assertNull($reloaded->getStatusAtEnd());

        $view = $this->views()->occurrence($reloaded);
        self::assertSame('todo', $view['statusAtStart']);
        self::assertNull($view['statusAtEnd']);
        self::assertTrue($view['addedAfterStart']);
        self::assertSame('not_planned', $view['expectedStatus']);
        self::assertNull($view['plannedStoryPoints']);
    }

    public function testATaskThatAlreadyTookPartInASprintKeepsItsCurrentStatus(): void
    {
        [$team, $type] = $this->newTeam();
        $closed = $this->persistSprint($team, 1, true);
        $task = $this->persistTask($team, $type, 5.0, TaskStatus::InProgress);
        $this->persistPlanned($closed, $task, 5.0);
        $this->persistSprint($team, 2, false);

        $occurrence = $this->service()->add((int) $team->getId(), (int) $task->getId());

        self::assertSame(TaskStatus::InProgress, $occurrence->getStatusAtStart());

        $reloaded = $this->reloadOccurrence($occurrence);
        self::assertSame(TaskStatus::InProgress, $reloaded->getStatusAtStart());
        self::assertSame(TaskStatus::InProgress, $reloaded->getTask()->getStatus());
        $this->assertOtherFieldsOfANotPlannedOccurrence($reloaded, 5.0, $type);
        self::assertNull($reloaded->getStatusAtEnd());

        $view = $this->views()->occurrence($reloaded);
        self::assertSame('in_progress', $view['statusAtStart']);
        self::assertNull($view['statusAtEnd']);
    }

    public function testATaskThatAlreadyTookPartInASprintInToDoKeepsToDo(): void
    {
        [$team, $type] = $this->newTeam();
        $closed = $this->persistSprint($team, 1, true);
        $task = $this->persistTask($team, $type, 2.0, TaskStatus::ToDo);
        $this->persistPlanned($closed, $task, 2.0);
        $this->persistSprint($team, 2, false);

        $occurrence = $this->service()->add((int) $team->getId(), (int) $task->getId());

        self::assertSame(TaskStatus::ToDo, $this->reloadOccurrence($occurrence)->getStatusAtStart());
    }

    public function testTheStatusAtStartIsKeptAtTheClosingAndReturnedByTheHistory(): void
    {
        [$team, $type] = $this->newTeam();
        $closed = $this->persistSprint($team, 1, true);
        $task = $this->persistTask($team, $type, 4.0, TaskStatus::InProgress);
        $this->persistPlanned($closed, $task, 4.0);
        $this->persistSprint($team, 2, false);

        $occurrence = $this->service()->add((int) $team->getId(), (int) $task->getId());

        $em = $this->entityManager();
        $reloaded = $this->reloadOccurrence($occurrence);
        $reloaded->recordClosing(TaskStatus::Done, 4.0, 0.0);
        $reloaded->getSprint()->close(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $em->flush();

        $final = $this->reloadOccurrence($occurrence);
        self::assertSame(TaskStatus::InProgress, $final->getStatusAtStart());
        self::assertSame(TaskStatus::Done, $final->getStatusAtEnd());
        $this->assertOtherFieldsOfANotPlannedOccurrence($final, 4.0, $type);

        $view = $this->views()->occurrence($final);
        self::assertSame('in_progress', $view['statusAtStart']);
        self::assertSame('done', $view['statusAtEnd']);
        self::assertTrue($view['addedAfterStart']);
        self::assertSame('not_planned', $view['expectedStatus']);
        self::assertNull($view['plannedStoryPoints']);
        self::assertEquals(4.0, $view['initialTotalStoryPoints']);
        self::assertEquals(4.0, $view['doneStoryPoints']);
        self::assertEquals(0.0, $view['revisedRemainingStoryPoints']);
    }

    private function assertOtherFieldsOfANotPlannedOccurrence(SprintOccurrence $occurrence, float $total, TaskType $type): void
    {
        self::assertTrue($occurrence->isAddedAfterStart());
        self::assertSame(ExpectedStatus::NotPlanned, $occurrence->getExpectedStatus());
        self::assertNull($occurrence->getPlannedStoryPoints());
        self::assertSame($total, $occurrence->getInitialTotalStoryPoints());
        self::assertSame($type->getId(), $occurrence->getTypeAtEntry()->getId());
    }

    private function service(): SprintTaskAddition
    {
        /** @var SprintTaskAddition */
        return static::getContainer()->get('test.'.SprintTaskAddition::class);
    }

    private function views(): SprintOccurrenceViewFactory
    {
        /** @var SprintOccurrenceViewFactory */
        return static::getContainer()->get(SprintOccurrenceViewFactory::class);
    }

    private function reloadOccurrence(SprintOccurrence $occurrence): SprintOccurrence
    {
        $em = $this->entityManager();
        $em->clear();
        $reloaded = $em->find(SprintOccurrence::class, $occurrence->getId());
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    /**
     * @return array{Team, TaskType}
     */
    private function newTeam(): array
    {
        $em = $this->entityManager();
        $team = new Team('Status team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Status type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired(false);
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
        $task = $em->find(Task::class, $task->getId());
        self::assertNotNull($sprint);
        self::assertNotNull($task);
        $em->persist(SprintOccurrence::planned($sprint, $task, $planned));
        $em->flush();
    }

    private function persistTask(Team $team, TaskType $type, ?float $storyPoints, TaskStatus $status): Task
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        $type = $em->find(TaskType::class, $type->getId());
        $creator = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($team);
        self::assertNotNull($type);
        self::assertNotNull($creator);
        $project = new Project('Status project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task('Status task', $project, $team, $type, $creator);
        $task->setBacklogPosition(0);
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
