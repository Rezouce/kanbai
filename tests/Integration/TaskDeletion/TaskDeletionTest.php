<?php

namespace App\Tests\Integration\TaskDeletion;

use App\Domain\Task\Exception\DeletionCommentRequiredException;
use App\Domain\Task\Exception\DoneTaskCannotBeDeletedException;
use App\Domain\Task\Exception\TaskAlreadyArchivedException;
use App\Domain\Task\Exception\TaskLockedInActiveSprintException;
use App\Domain\Task\TaskDeletionOutcome;
use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Repository\SprintOccurrenceRepository;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Task\TaskDeletion;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 034: task deletion use case, App\Service\Task\TaskDeletion.
 *
 * delete(Task $task, Developer $actor, ?string $comment): App\Domain\Task\TaskDeletionOutcome
 * (enum, cases Archived and Deleted); flushes. Any developer may delete. Rules, checked in this order:
 *
 * 1. Already archived task: App\Domain\Task\Exception\TaskAlreadyArchivedException (an archived
 *    task can never be restored nor archived/deleted again; the first archiving is kept).
 * 2. Done task (whatever its sprint history): App\Domain\Task\Exception\DoneTaskCannotBeDeletedException.
 * 3. Task in an active sprint (SprintOccurrenceRepository::isInActiveSprint()):
 *    App\Domain\Task\Exception\TaskLockedInActiveSprintException (shared with TASK 031/032).
 * 4. Task that has participated in a sprint (any SprintOccurrence, all its sprints closed):
 *    ARCHIVED, never physically deleted. The comment is mandatory (null or blank:
 *    App\Domain\Task\Exception\DeletionCommentRequiredException). Task::archive() is applied and the
 *    comment and the actor are kept in the task's history: Task::getArchiveComment(): ?string and
 *    Task::getArchivedBy(): ?Developer (both null while the task is not archived). The task keeps
 *    its content (comments, attachments and their files) and its sprint occurrences (closing data
 *    included). Returns TaskDeletionOutcome::Archived.
 * 5. Otherwise (never in a sprint): PHYSICALLY deleted together with its comments, attachments of
 *    every context (rows AND stored files, comment attachments included), approvals, assignments
 *    and blockage history. The comment, if any, is ignored. Returns TaskDeletionOutcome::Deleted.
 *
 * All exceptions are \DomainException; on any exception nothing changes.
 */
final class TaskDeletionTest extends KernelTestCase
{
    use TestStorageDirectoryTrait;

    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private TaskDeletion $deletion;
    private AttachmentStorage $storage;
    private string $suffix;
    private Developer $alice;
    private Developer $bob;
    private Developer $carol;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->deletion = self::getContainer()->get(TaskDeletion::class);
        $this->storage = self::getContainer()->get(AttachmentStorage::class);
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->newDeveloper('alice@example.com', 'Alice');
        $this->bob = $this->newDeveloper('bob@example.com', 'Bob');
        $this->carol = $this->newDeveloper('carol@example.com', 'Carol');
    }

    protected function tearDown(): void
    {
        self::wipeStorageDirectory();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- physical deletion

    /**
     * @return iterable<string, array{string}>
     */
    public static function notDoneStatuses(): iterable
    {
        yield 'todo' => ['todo'];
        yield 'in_progress' => ['in_progress'];
    }

    #[DataProvider('notDoneStatuses')]
    public function testATaskThatNeverJoinedASprintIsPhysicallyDeleted(string $status): void
    {
        $task = $this->newTask();
        $this->setTaskStatus($task, $status);
        $id = $task->getId();

        $outcome = $this->deletion->delete($task, $this->bob, null);

        self::assertSame(TaskDeletionOutcome::Deleted, $outcome);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM task WHERE id = ?', $id));
        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(Task::class, $id));
    }

    public function testPhysicalDeletionRemovesCommentsAttachmentsApprovalsAssignmentsAndBlockages(): void
    {
        $task = $this->newTask();
        $task->approve($this->bob);
        $task->approve($this->carol);
        $task->assign($this->bob);
        $task->assign($this->carol);
        $task->block($this->bob, 'Waiting for the API');
        $this->entityManager->flush();
        $task->unblock($this->carol);
        $this->entityManager->flush();
        $task->block($this->carol, 'Waiting again');
        $this->entityManager->flush();
        $comment = $this->newComment($task, $this->carol);
        $attachments = [
            $this->storage->storeForTask($task, $this->bob, 'task.txt', 'task'),
            $this->storage->storeForDescription($task, $this->bob, 'description.txt', 'description'),
            $this->storage->storeForDod($task, $this->bob, 'dod.txt', 'dod'),
            $this->storage->storeForComment($comment, $this->carol, 'comment.txt', 'comment'),
        ];
        $paths = array_map($this->storage->path(...), $attachments);
        foreach ($paths as $path) {
            self::assertFileExists($path);
        }
        $id = $task->getId();
        $commentId = $comment->getId();

        $outcome = $this->deletion->delete($task, $this->bob, null);

        self::assertSame(TaskDeletionOutcome::Deleted, $outcome);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM task WHERE id = ?', $id));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM comment WHERE task_id = ? OR id = ?', $id, $commentId));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM attachment WHERE task_id = ? OR comment_id = ?', $id, $commentId));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM approval WHERE task_id = ?', $id));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM task_assignment WHERE task_id = ?', $id));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM blockage WHERE task_id = ?', $id));
        foreach ($paths as $path) {
            self::assertFileDoesNotExist($path);
        }
    }

    public function testPhysicalDeletionLeavesTheOtherTasksUntouched(): void
    {
        $task = $this->newTask();
        $other = $this->newTask();
        $other->approve($this->bob);
        $other->assign($this->carol);
        $other->block($this->bob, 'Blocked too');
        $this->entityManager->flush();
        $otherComment = $this->newComment($other, $this->carol);
        $otherTaskAttachment = $this->storage->storeForTask($other, $this->bob, 'other.txt', 'other');
        $otherCommentAttachment = $this->storage->storeForComment($otherComment, $this->carol, 'other-comment.txt', 'other comment');
        $this->storage->storeForTask($task, $this->bob, 'deleted.txt', 'deleted');
        $otherId = $other->getId();

        $this->deletion->delete($task, $this->bob, null);

        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM task WHERE id = ?', $otherId));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM comment WHERE task_id = ?', $otherId));
        self::assertSame(2, $this->countRows('SELECT COUNT(*) FROM attachment WHERE task_id = ?', $otherId));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM approval WHERE task_id = ?', $otherId));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM task_assignment WHERE task_id = ?', $otherId));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM blockage WHERE task_id = ?', $otherId));
        self::assertSame('other', $this->storage->read($otherTaskAttachment));
        self::assertSame('other comment', $this->storage->read($otherCommentAttachment));
    }

    public function testTheCommentIsIgnoredForAPhysicalDeletion(): void
    {
        $task = $this->newTask();
        $id = $task->getId();

        $outcome = $this->deletion->delete($task, $this->bob, 'No longer needed');

        self::assertSame(TaskDeletionOutcome::Deleted, $outcome);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM task WHERE id = ?', $id));
    }

    // ---------------------------------------------------------------- archiving

    #[DataProvider('notDoneStatuses')]
    public function testATaskThatJoinedAClosedSprintIsArchivedWithTheComment(string $status): void
    {
        $task = $this->newTask();
        $this->addToSprint($task, closed: true);
        $this->setTaskStatus($task, $status);
        $id = $task->getId();
        $before = new \DateTimeImmutable('-5 seconds');

        $outcome = $this->deletion->delete($task, $this->bob, 'Abandoned after the sprint review');

        self::assertSame(TaskDeletionOutcome::Archived, $outcome);
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM task WHERE id = ?', $id));
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Task::class, $id);
        self::assertNotNull($reloaded);
        self::assertTrue($reloaded->isArchived());
        self::assertNotNull($reloaded->getArchivedAt());
        self::assertGreaterThanOrEqual($before, $reloaded->getArchivedAt());
        self::assertLessThanOrEqual(new \DateTimeImmutable('+5 seconds'), $reloaded->getArchivedAt());
        self::assertSame('Abandoned after the sprint review', $reloaded->getArchiveComment());
        self::assertNotNull($reloaded->getArchivedBy());
        self::assertSame($this->bob->getId(), $reloaded->getArchivedBy()->getId());
    }

    public function testANotArchivedTaskHasNoArchiveCommentNorAuthor(): void
    {
        $task = $this->newTask();
        $id = $task->getId();
        $this->entityManager->clear();

        $reloaded = $this->entityManager->find(Task::class, $id);

        self::assertNotNull($reloaded);
        self::assertNull($reloaded->getArchiveComment());
        self::assertNull($reloaded->getArchivedBy());
    }

    public function testArchivingKeepsTheSprintOccurrencesAndTheContent(): void
    {
        $task = $this->newTask();
        $task->approve($this->carol);
        $task->assign($this->carol);
        $task->block($this->carol, 'Blocked');
        $this->entityManager->flush();
        $sprint = $this->addToSprint($task, closed: true, closingComment: 'Not finished in time');
        $comment = $this->newComment($task, $this->carol);
        $taskAttachment = $this->storage->storeForTask($task, $this->bob, 'task.txt', 'task bytes');
        $commentAttachment = $this->storage->storeForComment($comment, $this->carol, 'comment.txt', 'comment bytes');
        $id = $task->getId();
        $sprintId = $sprint->getId();

        $this->deletion->delete($task, $this->bob, 'Out of scope');

        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM comment WHERE task_id = ?', $id));
        self::assertSame(2, $this->countRows('SELECT COUNT(*) FROM attachment WHERE task_id = ?', $id));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM approval WHERE task_id = ?', $id));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM task_assignment WHERE task_id = ?', $id));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM blockage WHERE task_id = ?', $id));
        self::assertSame('task bytes', $this->storage->read($taskAttachment));
        self::assertSame('comment bytes', $this->storage->read($commentAttachment));

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Task::class, $id);
        self::assertNotNull($reloaded);
        /** @var SprintOccurrenceRepository $occurrences */
        $occurrences = self::getContainer()->get(SprintOccurrenceRepository::class);
        $byTask = $occurrences->findByTask($reloaded);
        self::assertCount(1, $byTask);
        self::assertSame($sprintId, $byTask[0]->getSprint()->getId());
        self::assertSame('Not finished in time', $byTask[0]->getClosingComment());
        $reloadedSprint = $this->entityManager->find(Sprint::class, $sprintId);
        self::assertNotNull($reloadedSprint);
        self::assertSame([$id], array_map(
            static fn (SprintOccurrence $occurrence): ?int => $occurrence->getTask()->getId(),
            $occurrences->findBySprint($reloadedSprint),
        ));
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function missingComments(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'blank' => ["  \t\n "];
    }

    #[DataProvider('missingComments')]
    public function testArchivingRequiresAComment(?string $comment): void
    {
        $task = $this->newTask();
        $this->addToSprint($task, closed: true);
        $id = $task->getId();

        try {
            $this->deletion->delete($task, $this->bob, $comment);
            self::fail('DeletionCommentRequiredException expected.');
        } catch (DeletionCommentRequiredException $e) {
            self::assertInstanceOf(\DomainException::class, $e);
        }

        $this->assertUnchanged($id);
    }

    public function testAnArchivedTaskCannotBeDeletedNorArchivedAgain(): void
    {
        $task = $this->newTask();
        $this->addToSprint($task, closed: true);
        $id = $task->getId();
        $this->deletion->delete($task, $this->bob, 'First comment');
        $this->entityManager->clear();
        $archived = $this->entityManager->find(Task::class, $id);
        self::assertNotNull($archived);
        $archivedAt = $archived->getArchivedAt();
        $carol = $this->entityManager->find(Developer::class, $this->carol->getId());
        self::assertNotNull($carol);

        try {
            $this->deletion->delete($archived, $carol, 'Second comment');
            self::fail('TaskAlreadyArchivedException expected.');
        } catch (TaskAlreadyArchivedException $e) {
            self::assertInstanceOf(\DomainException::class, $e);
        }

        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM task WHERE id = ?', $id));
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Task::class, $id);
        self::assertNotNull($reloaded);
        self::assertEquals($archivedAt, $reloaded->getArchivedAt());
        self::assertSame('First comment', $reloaded->getArchiveComment());
        self::assertSame($this->bob->getId(), $reloaded->getArchivedBy()?->getId());
    }

    // ---------------------------------------------------------------- refusals

    /**
     * @return iterable<string, array{bool, ?string}>
     */
    public static function doneTasks(): iterable
    {
        yield 'in the backlog, never in a sprint' => [false, null];
        yield 'in the backlog, never in a sprint, with a comment' => [false, 'Please delete'];
        yield 'after a closed sprint' => [true, null];
        yield 'after a closed sprint, with a comment' => [true, 'Please delete'];
    }

    #[DataProvider('doneTasks')]
    public function testADoneTaskIsNeverDeleted(bool $joinedASprint, ?string $comment): void
    {
        $task = $this->newTask();
        $this->storage->storeForTask($task, $this->bob, 'kept.txt', 'kept');
        if ($joinedASprint) {
            $this->addToSprint($task, closed: true);
        }
        $this->setTaskStatus($task, 'done');
        $id = $task->getId();

        try {
            $this->deletion->delete($task, $this->bob, $comment);
            self::fail('DoneTaskCannotBeDeletedException expected.');
        } catch (DoneTaskCannotBeDeletedException $e) {
            self::assertInstanceOf(\DomainException::class, $e);
        }

        $this->assertUnchanged($id);
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM attachment WHERE task_id = ?', $id));
        self::assertCount(1, $this->storedFiles());
    }

    /**
     * @return iterable<string, array{bool, ?string}>
     */
    public static function tasksInAnActiveSprint(): iterable
    {
        yield 'first sprint, no comment' => [false, null];
        yield 'first sprint, with a comment' => [false, 'Please delete'];
        yield 'back in a sprint after a closed one' => [true, 'Please delete'];
    }

    #[DataProvider('tasksInAnActiveSprint')]
    public function testATaskInAnActiveSprintCannotBeDeleted(bool $afterAClosedSprint, ?string $comment): void
    {
        $task = $this->newTask();
        $this->storage->storeForTask($task, $this->bob, 'kept.txt', 'kept');
        if ($afterAClosedSprint) {
            $this->addToSprint($task, closed: true);
        }
        $this->addToSprint($task, closed: false);
        $id = $task->getId();

        try {
            $this->deletion->delete($task, $this->bob, $comment);
            self::fail('TaskLockedInActiveSprintException expected.');
        } catch (TaskLockedInActiveSprintException $e) {
            self::assertInstanceOf(\DomainException::class, $e);
        }

        $this->assertUnchanged($id);
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM attachment WHERE task_id = ?', $id));
        self::assertCount(1, $this->storedFiles());
    }

    // ---------------------------------------------------------------- helpers

    /**
     * The task still exists, not archived, without archive comment nor author.
     */
    private function assertUnchanged(int $id): void
    {
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM task WHERE id = ?', $id));
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Task::class, $id);
        self::assertNotNull($reloaded);
        self::assertFalse($reloaded->isArchived());
        self::assertNull($reloaded->getArchiveComment());
        self::assertNull($reloaded->getArchivedBy());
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
        $project = new Project('Task 034 project '.$unique);
        $team = new Team('Task 034 team '.$unique);
        $type = new TaskType('Task 034 type '.$unique);
        $association = new TeamTaskType($team, $type);
        $task = new Task('Fix the login page', $project, $team, $type, $this->alice);
        foreach ([$project, $team, $type, $association, $task] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        return $task;
    }

    /**
     * Adds the task to a new sprint of its team (closed or still active).
     */
    private function addToSprint(Task $task, bool $closed, ?string $closingComment = null): Sprint
    {
        $number = 1 + $this->countRows('SELECT COUNT(*) FROM sprint WHERE team_id = ?', $task->getTeam()->getId());
        $sprint = new Sprint($task->getTeam(), $number, 'Sprint '.$number.' - '.$this->suffix, new \DateTimeImmutable('-2 weeks'));
        $occurrence = SprintOccurrence::planned($sprint, $task, null);
        if ($closed) {
            $occurrence->recordClosing($task->getStatus(), 0.0, null, $closingComment);
            $sprint->close(new \DateTimeImmutable('-1 day'));
        }
        $this->entityManager->persist($sprint);
        $this->entityManager->persist($occurrence);
        $this->entityManager->flush();

        return $sprint;
    }

    private function newComment(Task $task, Developer $author): Comment
    {
        $comment = new Comment($task, $author, ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'A comment']]]]]);
        $this->entityManager->persist($comment);
        $this->entityManager->flush();

        return $comment;
    }

    /**
     * No transition API yet: the status is set in the database, then the task is reloaded.
     */
    private function setTaskStatus(Task $task, string $status): void
    {
        $this->connection->executeStatement('UPDATE task SET status = ? WHERE id = ?', [$status, $task->getId()]);
        $this->entityManager->refresh($task);
    }

    private function countRows(string $sql, int|string|null ...$parameters): int
    {
        return (int) $this->connection->fetchOne($sql, array_values($parameters));
    }

    /**
     * @return list<string> the files currently in the storage directory
     */
    private function storedFiles(): array
    {
        $directory = self::storageDirectory();
        if (!is_dir($directory)) {
            return [];
        }

        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
