<?php

namespace App\Tests\Integration\TaskHistory;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Task\TaskDeletion;
use App\Service\Task\TaskHistory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 091: the archiving of a task (TASK 034) is an entry of its history.
 *
 * App\Service\Task\TaskHistory::forTask(Task): TaskHistoryResult gets a public `archive` property:
 * null while the task is not archived, otherwise an archive entry (App\Service\Task\TaskArchiveEntry,
 * readonly) with the public properties
 * - `archivedBy`: ?Developer, the developer who archived the task;
 * - `archivedAt`: \DateTimeImmutable, the archiving date;
 * - `comment`: string, the mandatory deletion comment.
 * The sprints and blockages of the history are unchanged by the archiving.
 */
final class TaskArchiveHistoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private TaskHistory $history;
    private string $suffix;
    private Developer $alice;
    private Developer $bob;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->history = self::getContainer()->get(TaskHistory::class);
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->newDeveloper('alice@example.com', 'Alice');
        $this->bob = $this->newDeveloper('bob@example.com', 'Bob');
    }

    public function testANonArchivedTaskHasNoArchiveEntry(): void
    {
        $task = $this->newTask();
        $this->addToClosedSprint($task);

        $result = $this->history->forTask($task);

        self::assertNull($result->archive);
        self::assertCount(1, $result->sprints);
    }

    public function testTheArchivingIsAnEntryOfTheHistoryWithItsAuthorDateAndComment(): void
    {
        $task = $this->newTask();
        $this->addToClosedSprint($task);
        $before = new \DateTimeImmutable('-1 second');
        /** @var TaskDeletion $deletion */
        $deletion = self::getContainer()->get(TaskDeletion::class);
        $deletion->delete($task, $this->bob, 'Abandoned after the review');
        $id = $task->getId();
        $this->entityManager->clear();
        $task = $this->entityManager->find(Task::class, $id);
        self::assertNotNull($task);

        $result = $this->history->forTask($task);

        self::assertNotNull($result->archive);
        self::assertSame($this->bob->getId(), $result->archive->archivedBy?->getId());
        self::assertSame('Abandoned after the review', $result->archive->comment);
        self::assertInstanceOf(\DateTimeImmutable::class, $result->archive->archivedAt);
        self::assertGreaterThanOrEqual($before->getTimestamp(), $result->archive->archivedAt->getTimestamp());
        self::assertCount(1, $result->sprints, 'The sprint participations stay in the history.');
    }

    private function newDeveloper(string $email, string $name): Developer
    {
        $developer = new Developer($email, $name);
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    /**
     * A "To do" task created by Alice, in its own project/team/type.
     */
    private function newTask(): Task
    {
        $unique = $this->suffix.' '.bin2hex(random_bytes(3));
        $project = new Project('Task 091 project '.$unique);
        $team = new Team('Task 091 team '.$unique);
        $type = new TaskType('Task 091 type '.$unique);
        $association = new TeamTaskType($team, $type);
        $task = new Task('Fix the login page', $project, $team, $type, $this->alice);
        foreach ([$project, $team, $type, $association, $task] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        return $task;
    }

    private function addToClosedSprint(Task $task): void
    {
        $sprint = new Sprint($task->getTeam(), 1, 'Sprint 1 - '.$this->suffix, new \DateTimeImmutable('-2 weeks'));
        $occurrence = SprintOccurrence::planned($sprint, $task, null);
        $occurrence->recordClosing($task->getStatus(), 0.0, null);
        $sprint->close(new \DateTimeImmutable('-1 day'));
        $this->entityManager->persist($sprint);
        $this->entityManager->persist($occurrence);
        $this->entityManager->flush();
    }
}
