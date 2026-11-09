<?php

namespace App\Tests\Integration\SprintClosing;

use App\Domain\Comment\Exception\ClosingCommentImmutableException;
use App\Domain\Sprint\Exception\InvalidSprintClosingTaskException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\NoActiveSprintException;
use App\Domain\Sprint\Exception\SprintAlreadyClosedException;
use App\Domain\Sprint\Exception\SprintClosingRefusedException;
use App\Domain\Task\TaskStatus;
use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Repository\AttachmentRepository;
use App\Repository\CommentRepository;
use App\Repository\SprintOccurrenceRepository;
use App\Service\Comment\Comments;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Sprint\SprintClosing;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 054: definitive closing of the sprint.
 *
 * App\Service\Sprint\SprintClosing::close(int $teamId, array $entriesByTaskId, Developer $author): Sprint
 * - Entries as SprintClosingRecording::record() (TASK 053): array<int, array{done: ?float,
 *   remaining: ?float, comment?: ?string}>.
 * - One transaction of its own (atomic): SprintClosingRecording::record() (team row locked first,
 *   then the tasks; closing values and comments written), then Sprint::close() with the exact
 *   instant of the closing (UTC, microseconds), flushed and committed. Returns the closed sprint.
 * - Errors of record(): InvalidSprintTeamException (unknown team), NoActiveSprintException (no
 *   active sprint, e.g. already closed), InvalidSprintClosingTaskException,
 *   SprintClosingRefusedException; on a business error nothing is written and the entity manager
 *   stays open.
 * - The tasks keep their current status, their backlog position and their blockage; nothing else
 *   is changed on them.
 *
 * Immutable history:
 * - SprintOccurrence::recordClosing() on an occurrence of a closed sprint throws
 *   SprintAlreadyClosedException (closing data written once, in the closing transaction).
 * - A closing comment (Comment::getSprintOccurrence() not null) can no longer be edited, deleted
 *   or given attachments, even by its author: Comments::edit()/delete()/addAttachment() throw
 *   App\Domain\Comment\Exception\ClosingCommentImmutableException (checked before the author).
 *   Comment::isClosingComment(): bool.
 */
final class SprintClosingTest extends KernelTestCase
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

    public function testClosesTheSprintAtTheExactInstantAndKeepsTheClosingData(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $done = $this->persistTask($team, $type, 0, 3.0, TaskStatus::Done);
        $inProgress = $this->persistTask($team, $type, 1, 5.0, TaskStatus::InProgress);
        $blocked = $this->persistTask($team, $type, 2, 2.0, TaskStatus::ToDo);
        $em = $this->entityManager();
        $em->persist($blocked->block($this->alice, 'Waiting for the API'));
        $em->persist(SprintOccurrence::planned($sprint, $done, 3.0));
        $em->persist(SprintOccurrence::planned($sprint, $inProgress, 5.0));
        $em->persist(SprintOccurrence::planned($sprint, $blocked, 2.0));
        $em->flush();
        $sprintId = $sprint->getId();

        $before = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $closed = $this->closing()->close((int) $team->getId(), [
            (int) $done->getId() => ['done' => 3.0, 'remaining' => null],
            (int) $inProgress->getId() => ['done' => 2.0, 'remaining' => 4.0, 'comment' => 'Harder than expected'],
            (int) $blocked->getId() => ['done' => 0.0, 'remaining' => 2.0, 'comment' => 'Not started'],
        ], $this->alice);
        $after = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        self::assertSame($sprintId, $closed->getId());
        self::assertFalse($closed->isActive());
        $endedAt = $closed->getEndedAt();
        self::assertNotNull($endedAt);
        self::assertSame('UTC', $endedAt->getTimezone()->getName());
        self::assertGreaterThanOrEqual($before, $endedAt);
        self::assertLessThanOrEqual($after, $endedAt);
        self::assertFalse($em->getConnection()->isTransactionActive());

        $em->clear();
        $reloaded = $em->find(Sprint::class, $sprintId);
        self::assertNotNull($reloaded);
        self::assertFalse($reloaded->isActive());
        // Stored with its microseconds.
        self::assertSame($endedAt->format('Y-m-d H:i:s.u'), $reloaded->getEndedAt()?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'));

        $occurrences = [];
        foreach ($this->occurrences()->findBySprint($reloaded) as $occurrence) {
            $occurrences[$occurrence->getTask()->getId()] = $occurrence;
        }
        self::assertSame(TaskStatus::Done, $occurrences[$done->getId()]->getStatusAtEnd());
        self::assertSame(3.0, $occurrences[$done->getId()]->getDoneStoryPoints());
        self::assertSame(0.0, $occurrences[$done->getId()]->getRevisedRemainingStoryPoints());
        self::assertSame(TaskStatus::InProgress, $occurrences[$inProgress->getId()]->getStatusAtEnd());
        self::assertSame(2.0, $occurrences[$inProgress->getId()]->getDoneStoryPoints());
        self::assertSame(4.0, $occurrences[$inProgress->getId()]->getRevisedRemainingStoryPoints());
        self::assertSame(5.0, $occurrences[$inProgress->getId()]->getPlannedStoryPoints());
        self::assertSame(TaskStatus::ToDo, $occurrences[$blocked->getId()]->getStatusAtEnd());
        self::assertCount(2, $this->comments()->findBySprint($reloaded));

        // The tasks keep their status, their backlog position and their blockage.
        $reloadedDone = $em->find(Task::class, $done->getId());
        $reloadedInProgress = $em->find(Task::class, $inProgress->getId());
        $reloadedBlocked = $em->find(Task::class, $blocked->getId());
        self::assertNotNull($reloadedDone);
        self::assertNotNull($reloadedInProgress);
        self::assertNotNull($reloadedBlocked);
        self::assertSame(TaskStatus::Done, $reloadedDone->getStatus());
        self::assertSame(TaskStatus::InProgress, $reloadedInProgress->getStatus());
        self::assertSame(1, $reloadedInProgress->getBacklogPosition());
        self::assertSame(TaskStatus::ToDo, $reloadedBlocked->getStatus());
        self::assertTrue($reloadedBlocked->isBlocked());
        self::assertFalse($this->occurrences()->isInActiveSprint($reloadedInProgress));
    }

    public function testASecondClosingIsRefused(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $task = $this->persistTask($team, $type, 0, 1.0, TaskStatus::Done);
        $this->entityManager()->persist(SprintOccurrence::planned($sprint, $task, 1.0));
        $this->entityManager()->flush();
        $entries = [(int) $task->getId() => ['done' => 1.0, 'remaining' => 0.0]];

        $closed = $this->closing()->close((int) $team->getId(), $entries, $this->alice);
        $endedAt = $closed->getEndedAt();

        try {
            $this->closing()->close((int) $team->getId(), $entries, $this->alice);
            self::fail('A closed sprint was closed again.');
        } catch (NoActiveSprintException) {
        }

        $em = $this->entityManager();
        self::assertTrue($em->isOpen());
        $em->clear();
        $reloaded = $em->find(Sprint::class, $sprint->getId());
        self::assertNotNull($reloaded);
        self::assertEquals($endedAt, $reloaded->getEndedAt());
    }

    public function testRefusedClosingWritesNothing(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $changed = $this->persistTask($team, $type, 0, 5.0, TaskStatus::InProgress);
        $kept = $this->persistTask($team, $type, 1, 3.0, TaskStatus::Done);
        $em = $this->entityManager();
        $em->persist(SprintOccurrence::planned($sprint, $changed, 5.0));
        $em->persist(SprintOccurrence::planned($sprint, $kept, 3.0));
        $em->flush();
        $sprintId = $sprint->getId();

        try {
            $this->closing()->close((int) $team->getId(), [
                (int) $changed->getId() => ['done' => 4.0, 'remaining' => 3.0],
                (int) $kept->getId() => ['done' => 3.0, 'remaining' => 0.0, 'comment' => 'Fine'],
            ], $this->alice);
            self::fail('Modified story points without comment accepted.');
        } catch (SprintClosingRefusedException) {
        }

        self::assertTrue($em->isOpen());
        self::assertFalse($em->getConnection()->isTransactionActive());
        $em->clear();
        $reloaded = $em->find(Sprint::class, $sprintId);
        self::assertNotNull($reloaded);
        self::assertTrue($reloaded->isActive());
        foreach ($this->occurrences()->findBySprint($reloaded) as $occurrence) {
            self::assertNull($occurrence->getStatusAtEnd());
            self::assertNull($occurrence->getDoneStoryPoints());
        }
        self::assertSame([], $this->comments()->findBySprint($reloaded));
    }

    public function testBusinessErrors(): void
    {
        [$team, $type] = $this->newTeam();
        $other = $this->persistTask($team, $type, 0, 1.0, TaskStatus::InProgress);

        try {
            $this->closing()->close((int) $team->getId(), [], $this->alice);
            self::fail('Closing without active sprint accepted.');
        } catch (NoActiveSprintException) {
        }

        try {
            $this->closing()->close(999999999, [],$this->alice);
            self::fail('Closing for an unknown team accepted.');
        } catch (InvalidSprintTeamException) {
        }

        $sprint = $this->persistSprint($team);
        $task = $this->persistTask($team, $type, 1, 1.0, TaskStatus::Done);
        $this->entityManager()->persist(SprintOccurrence::planned($sprint, $task, 1.0));
        $this->entityManager()->flush();

        try {
            $this->closing()->close((int) $team->getId(), [
                (int) $task->getId() => ['done' => 1.0, 'remaining' => 0.0],
                (int) $other->getId() => ['done' => 1.0, 'remaining' => 0.0],
            ], $this->alice);
            self::fail('A task outside the sprint accepted.');
        } catch (InvalidSprintClosingTaskException) {
        }

        self::assertTrue($this->entityManager()->isOpen());
        $this->entityManager()->clear();
        self::assertTrue($this->entityManager()->find(Sprint::class, $sprint->getId())?->isActive());
    }

    public function testClosingDataOfAClosedSprintCannotBeRewritten(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $task = $this->persistTask($team, $type, 0, 1.0, TaskStatus::Done);
        $occurrence = SprintOccurrence::planned($sprint, $task, 1.0);
        $this->entityManager()->persist($occurrence);
        $this->entityManager()->flush();

        $this->closing()->close((int) $team->getId(), [(int) $task->getId() => ['done' => 1.0, 'remaining' => 0.0]], $this->alice);

        $this->entityManager()->clear();
        $reloaded = $this->entityManager()->find(SprintOccurrence::class, $occurrence->getId());
        self::assertNotNull($reloaded);

        $this->expectException(SprintAlreadyClosedException::class);
        $reloaded->recordClosing(TaskStatus::InProgress, 0.0, 1.0);
    }

    public function testClosingCommentsAreImmutable(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $task = $this->persistTask($team, $type, 0, 5.0, TaskStatus::InProgress);
        $this->entityManager()->persist(SprintOccurrence::planned($sprint, $task, 5.0));
        $this->entityManager()->flush();

        $closed = $this->closing()->close((int) $team->getId(), [(int) $task->getId() => ['done' => 2.0, 'remaining' => 4.0, 'comment' => 'Bigger']], $this->alice);

        $em = $this->entityManager();
        $em->clear();
        $sprintReloaded = $em->find(Sprint::class, $closed->getId());
        self::assertNotNull($sprintReloaded);
        [$comment] = $this->comments()->findBySprint($sprintReloaded);
        self::assertTrue($comment->isClosingComment());
        $author = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($author);
        $content = $comment->getContent();
        $newContent = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Rewritten']]]]];

        try {
            $this->commentService()->edit($comment, $author, $newContent);
            self::fail('A closing comment was edited.');
        } catch (ClosingCommentImmutableException) {
        }

        try {
            $this->commentService()->delete($comment, $author);
            self::fail('A closing comment was deleted.');
        } catch (ClosingCommentImmutableException) {
        }

        $file = new \SplFileInfo(tempnam(sys_get_temp_dir(), 'closing'));
        file_put_contents($file->getPathname(), 'notes');
        try {
            $this->commentService()->addAttachment($comment, $author, $file, 'notes.txt', true);
            self::fail('An attachment was added to a closing comment.');
        } catch (ClosingCommentImmutableException) {
        } finally {
            @unlink($file->getPathname());
        }

        $em->clear();
        $reloaded = $em->find(Comment::class, $comment->getId());
        self::assertNotNull($reloaded);
        self::assertSame($content, $reloaded->getContent());
        self::assertSame([], $this->attachments()->findByComment($reloaded));

        // A regular comment stays editable by its author.
        $author = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($author);
        $regular = $this->commentService()->add($reloaded->getTask(), $author, $content);
        self::assertFalse($regular->isClosingComment());
        $this->commentService()->edit($regular, $author, $newContent);
        self::assertSame($newContent, $regular->getContent());
    }

    private function closing(): SprintClosing
    {
        /** @var SprintClosing */
        return static::getContainer()->get('test.'.SprintClosing::class);
    }

    private function commentService(): Comments
    {
        /** @var Comments */
        return static::getContainer()->get(Comments::class);
    }

    private function occurrences(): SprintOccurrenceRepository
    {
        /** @var SprintOccurrenceRepository */
        return static::getContainer()->get(SprintOccurrenceRepository::class);
    }

    private function attachments(): AttachmentRepository
    {
        /** @var AttachmentRepository */
        return static::getContainer()->get(AttachmentRepository::class);
    }

    private function comments(): CommentRepository
    {
        /** @var CommentRepository */
        return static::getContainer()->get(CommentRepository::class);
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

    private function persistSprint(Team $team): Sprint
    {
        $sprint = new Sprint($team, 1, 'Sprint 1 - '.$team->getName(), new \DateTimeImmutable('-5 days'));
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
