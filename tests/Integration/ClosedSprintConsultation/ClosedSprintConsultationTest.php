<?php

namespace App\Tests\Integration\ClosedSprintConsultation;

use App\Domain\Sprint\Exception\SprintNotClosedException;
use App\Domain\Sprint\Exception\SprintNotFoundException;
use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Sprint\ClosedSprintConsultation;
use App\Service\Sprint\ClosedSprintDetail;
use App\Service\Sprint\ClosedSprintItem;
use App\Service\Sprint\SprintClosing;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 055: App\Service\Sprint\ClosedSprintConsultation (read only, nothing is written).
 *
 * - listForTeam(Team): list<Sprint>, every closed sprint of the team (active sprint excluded),
 *   most recently closed first (endedAt DESC, then id DESC; SprintRepository::findClosedForTeam()).
 * - get(int $sprintId): ClosedSprintDetail {sprint, items: list<ClosedSprintItem {occurrence,
 *   closingComment: ?Comment}>}, items in the order the tasks entered the sprint
 *   (SprintOccurrenceRepository::findBySprint()), closing comments from
 *   CommentRepository::findBySprint() (no query per item). Archived tasks are included.
 *   Unknown sprint: App\Domain\Sprint\Exception\SprintNotFoundException; active sprint:
 *   App\Domain\Sprint\Exception\SprintNotClosedException.
 */
final class ClosedSprintConsultationTest extends KernelTestCase
{
    private string $suffix;
    private Developer $author;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->suffix = bin2hex(random_bytes(4));
        $this->author = new Developer('closed-'.$this->suffix.'@example.com', 'Closed '.$this->suffix);
        $this->author->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->em()->persist($this->author);
        $this->em()->flush();
    }

    public function testListsTheClosedSprintsMostRecentFirst(): void
    {
        [$team, $type] = $this->newTeam();
        $old = $this->closedSprint($team, $type, 1);
        $recent = $this->closedSprint($team, $type, 2);
        $active = $this->persistSprint($team, 3);

        $sprints = $this->consultation()->listForTeam($this->managed(Team::class, $team->getId()));

        self::assertSame(
            [$recent->getId(), $old->getId()],
            array_map(static fn (Sprint $sprint): ?int => $sprint->getId(), $sprints),
        );
        self::assertNotContains($active->getId(), array_map(static fn (Sprint $sprint): ?int => $sprint->getId(), $sprints));
    }

    public function testGetReturnsTheOccurrencesAndTheirClosingComments(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, 1);
        $first = $this->persistTask($team, $type, 'First', 0, 3.0, TaskStatus::InProgress);
        $this->persistPlanned($sprint, $first, 3.0);
        $second = $this->persistTask($team, $type, 'Second', 1, 2.0, TaskStatus::Done);
        $this->persistPlanned($sprint, $second, 2.0);
        $this->close($team, [
            (int) $first->getId() => ['done' => 1.0, 'remaining' => 4.0, 'comment' => 'Bigger'],
            (int) $second->getId() => ['done' => 2.0, 'remaining' => null],
        ]);

        $detail = $this->consultation()->get((int) $sprint->getId());

        self::assertInstanceOf(ClosedSprintDetail::class, $detail);
        self::assertSame($sprint->getId(), $detail->sprint->getId());
        self::assertFalse($detail->sprint->isActive());
        self::assertCount(2, $detail->items);
        self::assertContainsOnlyInstancesOf(ClosedSprintItem::class, $detail->items);
        [$firstItem, $secondItem] = $detail->items;
        self::assertInstanceOf(SprintOccurrence::class, $firstItem->occurrence);
        self::assertSame($first->getId(), $firstItem->occurrence->getTask()->getId());
        self::assertSame(1.0, $firstItem->occurrence->getDoneStoryPoints());
        self::assertNotNull($firstItem->closingComment);
        self::assertSame($firstItem->occurrence->getId(), $firstItem->closingComment->getSprintOccurrence()?->getId());
        self::assertSame($second->getId(), $secondItem->occurrence->getTask()->getId());
        self::assertNull($secondItem->closingComment);
    }

    public function testArchivedTasksAreIncluded(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, 1);
        $task = $this->persistTask($team, $type, 'Archived', 0, 3.0, TaskStatus::InProgress);
        $this->persistPlanned($sprint, $task, 3.0);
        $this->close($team, [(int) $task->getId() => ['done' => 0.0, 'remaining' => 3.0, 'comment' => 'Not started']]);
        $managed = $this->managed(Task::class, $task->getId());
        $managed->archive($this->managed(Developer::class, $this->author->getId()), 'Gone');
        $this->em()->flush();
        $this->em()->clear();

        $detail = $this->consultation()->get((int) $sprint->getId());

        self::assertCount(1, $detail->items);
        self::assertTrue($detail->items[0]->occurrence->getTask()->isArchived());
    }

    public function testUnknownSprint(): void
    {
        $this->expectException(SprintNotFoundException::class);

        $this->consultation()->get(999999999);
    }

    public function testActiveSprintIsRefused(): void
    {
        [$team] = $this->newTeam();
        $sprint = $this->persistSprint($team, 1);

        $this->expectException(SprintNotClosedException::class);

        $this->consultation()->get((int) $sprint->getId());
    }

    public function testSprintHasNoReopeningMethod(): void
    {
        self::assertFalse(method_exists(Sprint::class, 'reopen'));
        self::assertFalse(method_exists(Sprint::class, 'open'));
        self::assertFalse(method_exists(Sprint::class, 'setEndedAt'));
    }

    private function consultation(): ClosedSprintConsultation
    {
        /** @var ClosedSprintConsultation $service */
        $service = static::getContainer()->get('test.'.ClosedSprintConsultation::class);

        return $service;
    }

    private function closedSprint(Team $team, TaskType $type, int $number): Sprint
    {
        $sprint = $this->persistSprint($team, $number);
        $task = $this->persistTask($team, $type, 'Task '.$number, $number, 1.0, TaskStatus::Done);
        $this->persistPlanned($sprint, $task, 1.0);
        $this->close($team, [(int) $task->getId() => ['done' => 1.0, 'remaining' => null]]);

        return $sprint;
    }

    /**
     * @param array<int, array{done: ?float, remaining: ?float, comment?: ?string}> $entries
     */
    private function close(Team $team, array $entries): void
    {
        /** @var SprintClosing $closing */
        $closing = static::getContainer()->get('test.'.SprintClosing::class);
        $closing->close((int) $team->getId(), $entries, $this->managed(Developer::class, $this->author->getId()));
        $this->em()->clear();
    }

    /**
     * @return array{Team, TaskType}
     */
    private function newTeam(): array
    {
        $em = $this->em();
        $team = new Team('Closed consultation team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Closed consultation type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired(false);
        $em->persist($team);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

        return [$team, $type];
    }

    private function persistSprint(Team $team, int $number): Sprint
    {
        $team = $this->managed(Team::class, $team->getId());
        $sprint = new Sprint($team, $number, 'Sprint '.$number.' - '.$team->getName(), new \DateTimeImmutable('-'.(10 - $number).' days'));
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

    private function persistTask(Team $team, TaskType $type, string $title, int $position, ?float $storyPoints, TaskStatus $status): Task
    {
        $project = new Project('Closed consultation project '.$this->suffix.' '.bin2hex(random_bytes(3)));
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

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
