<?php

namespace App\Tests\Integration\SprintClosingComment;

use App\Domain\Sprint\ExpectedStatus;
use App\Domain\Sprint\Exception\SprintClosingRefusedException;
use App\Domain\Sprint\SprintClosingViolation;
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
use App\Repository\CommentRepository;
use App\Repository\SprintOccurrenceRepository;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Sprint\SprintClosingPreparation;
use App\Service\Sprint\SprintClosingRecording;
use App\Service\Sprint\SprintClosingValidationItem;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 053: comment of the story points modifications at the sprint closing.
 *
 * Validation (SprintClosingPreparation::validate(), TASK 052):
 * - Entries become array<int, array{done: ?float, remaining: ?float, comment?: ?string}> (comment
 *   optional, plain text).
 * - SprintClosingValidationItem gains public bool $storyPointsModified
 *   (SprintClosingRule::storyPointsModified() against the initial total of the occurrence) and
 *   public ?string $comment (trimmed, null when empty or blank).
 * - When the story points are modified without comment, SprintClosingViolation::CommentRequired is
 *   added after the violations of SprintClosingRule::check(), so canClose() is false.
 *
 * Recording: App\Service\Sprint\SprintClosingRecording::record(int $teamId, array $entriesByTaskId, Developer $author): SprintClosingValidationResult
 * - Same entries as validate(); runs inside the caller's transaction (\LogicException otherwise),
 *   for the definitive closing of TASK 054 to call it in its own transaction (it does not end the
 *   sprint). Validates through SprintClosingPreparation::validate() (same locks, same errors).
 * - Refused (canClose() false): App\Domain\Sprint\Exception\SprintClosingRefusedException, whose
 *   getResult() is the validation result; nothing is written.
 * - Accepted, for each occurrence: SprintOccurrence::recordClosing(TaskStatus $statusAtEnd, float $done, ?float $remaining)
 *   with the current task status, the done value and the remaining value (a Done task with an
 *   empty remaining value is stored 0.0). The start snapshot (planned, initial total, status at
 *   start, expected status) is never overwritten. When a comment is given (modified or not), an
 *   App\Entity\Comment is created on the task, authored by $author, with the content
 *   PlainTextDocument::fromText($comment), associated with the occurrence
 *   (Comment::getSprintOccurrence()). Flushed; returns the validation result.
 *
 * Comment model (TASK 030 extended):
 * - new Comment(Task $task, Developer $author, array $content, ?SprintOccurrence $sprintOccurrence = null);
 *   \InvalidArgumentException when the occurrence is of another task. getSprintOccurrence(): ?SprintOccurrence.
 *   At most one comment per occurrence (unique), nullable column sprint_occurrence_id.
 * - CommentRepository::findByTask() keeps listing every comment of the task (closing ones
 *   included: history of the task); CommentRepository::findBySprint(Sprint $sprint): list<Comment>
 *   lists the comments associated with the occurrences of the sprint, in the order of the
 *   occurrences (SprintOccurrenceRepository::findBySprint()).
 * - SprintOccurrence no longer holds a closing comment of its own (closingComment removed).
 */
final class SprintClosingCommentTest extends KernelTestCase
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

    public function testValidationRequiresACommentWhenTheStoryPointsChange(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, false);
        $changed = $this->persistTask($team, $type, 0, 5.0, TaskStatus::InProgress);
        $kept = $this->persistTask($team, $type, 1, 3.0, TaskStatus::Done);
        $withoutEstimate = $this->persistTask($team, $type, 2, null, TaskStatus::InProgress);
        $em = $this->entityManager();
        $em->persist(SprintOccurrence::planned($sprint, $changed, 3.0));
        $em->persist(SprintOccurrence::planned($sprint, $kept, 3.0));
        $em->persist(SprintOccurrence::planned($sprint, $withoutEstimate, null));
        $em->flush();

        $result = $em->wrapInTransaction(fn () => $this->preparation()->validate((int) $team->getId(), [
            (int) $changed->getId() => ['done' => 4.0, 'remaining' => 3.0, 'comment' => "   \n "],
            (int) $kept->getId() => ['done' => 3.0, 'remaining' => null],
            (int) $withoutEstimate->getId() => ['done' => 1.0, 'remaining' => 1.0],
        ]));

        self::assertFalse($result->canClose());
        $byTask = $this->byTask($result->items);
        self::assertTrue($byTask[$changed->getId()]->storyPointsModified);
        self::assertNull($byTask[$changed->getId()]->comment);
        self::assertSame([SprintClosingViolation::CommentRequired], $byTask[$changed->getId()]->violations);
        self::assertFalse($byTask[$kept->getId()]->storyPointsModified);
        self::assertSame([], $byTask[$kept->getId()]->violations);
        // Planned without story points: no commitment to compare with, the comment is optional.
        self::assertTrue($byTask[$withoutEstimate->getId()]->storyPointsModified);
        self::assertSame([], $byTask[$withoutEstimate->getId()]->violations);

        // The comment requirement comes after the other violations.
        $result = $em->wrapInTransaction(fn () => $this->preparation()->validate((int) $team->getId(), [
            (int) $changed->getId() => ['done' => 1.0, 'remaining' => 0.0],
            (int) $kept->getId() => ['done' => 3.0, 'remaining' => 0.0, 'comment' => 'Optional'],
            (int) $withoutEstimate->getId() => ['done' => 1.0, 'remaining' => 1.0, 'comment' => '  Not estimated  '],
        ]));

        $byTask = $this->byTask($result->items);
        self::assertSame([SprintClosingViolation::RemainingStoryPointsNotPositive, SprintClosingViolation::CommentRequired], $byTask[$changed->getId()]->violations);
        self::assertSame([], $byTask[$kept->getId()]->violations);
        self::assertSame('Optional', $byTask[$kept->getId()]->comment);
        self::assertSame([], $byTask[$withoutEstimate->getId()]->violations);
        self::assertSame('Not estimated', $byTask[$withoutEstimate->getId()]->comment);

        $result = $em->wrapInTransaction(fn () => $this->preparation()->validate((int) $team->getId(), [
            (int) $changed->getId() => ['done' => 4.0, 'remaining' => 3.0, 'comment' => 'Bigger than expected'],
            (int) $kept->getId() => ['done' => 3.0, 'remaining' => 0.0],
            (int) $withoutEstimate->getId() => ['done' => 1.0, 'remaining' => 1.0, 'comment' => 'Not estimated'],
        ]));
        self::assertTrue($result->canClose());
    }

    public function testRecordsTheClosingValuesAndTheComments(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, false);
        $changed = $this->persistTask($team, $type, 0, 5.0, TaskStatus::InProgress);
        $kept = $this->persistTask($team, $type, 1, 3.0, TaskStatus::Done);
        $optional = $this->persistTask($team, $type, 2, 2.0, TaskStatus::InProgress);
        $em = $this->entityManager();
        $em->persist(SprintOccurrence::planned($sprint, $changed, 3.0));
        $em->persist(SprintOccurrence::planned($sprint, $kept, 3.0));
        $em->flush();
        $em->persist(SprintOccurrence::addedDuringSprint($sprint, $optional));
        $em->flush();
        $sprintId = $sprint->getId();

        $result = $em->wrapInTransaction(fn () => $this->recording()->record((int) $team->getId(), [
            (int) $changed->getId() => ['done' => 4.0, 'remaining' => 3.5, 'comment' => "Bigger than expected\nAPI changed"],
            (int) $kept->getId() => ['done' => 3.0, 'remaining' => null],
            (int) $optional->getId() => ['done' => 1.0, 'remaining' => 1.0, 'comment' => 'On track'],
        ], $this->alice));

        self::assertTrue($result->canClose());
        self::assertSame($sprintId, $result->sprint->getId());

        $em->clear();
        $reloadedSprint = $em->find(Sprint::class, $sprintId);
        self::assertNotNull($reloadedSprint);
        self::assertTrue($reloadedSprint->isActive());
        $occurrences = [];
        foreach ($this->occurrences()->findBySprint($reloadedSprint) as $occurrence) {
            $occurrences[$occurrence->getTask()->getId()] = $occurrence;
        }

        $first = $occurrences[$changed->getId()];
        self::assertSame(TaskStatus::InProgress, $first->getStatusAtEnd());
        self::assertSame(4.0, $first->getDoneStoryPoints());
        self::assertSame(3.5, $first->getRevisedRemainingStoryPoints());
        // Initial values kept apart from the revised ones.
        self::assertSame(3.0, $first->getPlannedStoryPoints());
        self::assertSame(5.0, $first->getInitialTotalStoryPoints());
        self::assertSame(TaskStatus::InProgress, $first->getStatusAtStart());
        self::assertSame(ExpectedStatus::InProgress, $first->getExpectedStatus());

        $second = $occurrences[$kept->getId()];
        self::assertSame(TaskStatus::Done, $second->getStatusAtEnd());
        self::assertSame(3.0, $second->getDoneStoryPoints());
        self::assertSame(0.0, $second->getRevisedRemainingStoryPoints());
        self::assertSame(3.0, $second->getInitialTotalStoryPoints());

        $third = $occurrences[$optional->getId()];
        self::assertSame(1.0, $third->getDoneStoryPoints());
        self::assertSame(1.0, $third->getRevisedRemainingStoryPoints());
        self::assertSame(2.0, $third->getInitialTotalStoryPoints());
        self::assertNull($third->getPlannedStoryPoints());

        // Comments: on the task, associated with the occurrence, listed for the task and the sprint.
        $comments = $this->comments()->findBySprint($reloadedSprint);
        self::assertCount(2, $comments);
        [$firstComment, $secondComment] = $comments;
        self::assertSame($changed->getId(), $firstComment->getTask()->getId());
        self::assertSame($first->getId(), $firstComment->getSprintOccurrence()?->getId());
        self::assertSame($this->alice->getId(), $firstComment->getAuthor()->getId());
        self::assertSame([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Bigger than expected']]],
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'API changed']]],
            ],
        ], $firstComment->getContent());
        self::assertSame($optional->getId(), $secondComment->getTask()->getId());
        self::assertSame($third->getId(), $secondComment->getSprintOccurrence()?->getId());

        $reloadedTask = $em->find(Task::class, $changed->getId());
        self::assertNotNull($reloadedTask);
        $taskComments = $this->comments()->findByTask($reloadedTask);
        self::assertSame([$firstComment->getId()], array_map(static fn (Comment $comment): ?int => $comment->getId(), $taskComments));
        $keptTask = $em->find(Task::class, $kept->getId());
        self::assertNotNull($keptTask);
        self::assertSame([], $this->comments()->findByTask($keptTask));
    }

    public function testRefusedRecordingWritesNothing(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, false);
        $changed = $this->persistTask($team, $type, 0, 5.0, TaskStatus::InProgress);
        $kept = $this->persistTask($team, $type, 1, 3.0, TaskStatus::Done);
        $em = $this->entityManager();
        $em->persist(SprintOccurrence::planned($sprint, $changed, 3.0));
        $em->persist(SprintOccurrence::planned($sprint, $kept, 3.0));
        $em->flush();
        $sprintId = $sprint->getId();

        // Committed whatever happens: the refusal itself must not have written anything.
        $connection = $em->getConnection();
        $connection->beginTransaction();
        try {
            $this->recording()->record((int) $team->getId(), [
                (int) $changed->getId() => ['done' => 4.0, 'remaining' => 3.0],
                (int) $kept->getId() => ['done' => 3.0, 'remaining' => 0.0, 'comment' => 'Done'],
            ], $this->alice);
            self::fail('Modified story points without comment accepted.');
        } catch (SprintClosingRefusedException $e) {
            $items = $this->byTask($e->getResult()->items);
            self::assertSame([SprintClosingViolation::CommentRequired], $items[$changed->getId()]->violations);
            self::assertSame([], $items[$kept->getId()]->violations);
        } finally {
            $em->flush();
            $connection->commit();
        }

        $em->clear();
        $reloadedSprint = $em->find(Sprint::class, $sprintId);
        self::assertNotNull($reloadedSprint);
        foreach ($this->occurrences()->findBySprint($reloadedSprint) as $occurrence) {
            self::assertNull($occurrence->getStatusAtEnd());
            self::assertNull($occurrence->getDoneStoryPoints());
            self::assertNull($occurrence->getRevisedRemainingStoryPoints());
        }
        self::assertSame([], $this->comments()->findBySprint($reloadedSprint));
    }

    public function testRecordingRunsInsideATransaction(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, false);
        $task = $this->persistTask($team, $type, 0, 1.0, TaskStatus::Done);
        $this->entityManager()->persist(SprintOccurrence::planned($sprint, $task, 1.0));
        $this->entityManager()->flush();

        $this->expectException(\LogicException::class);

        $this->recording()->record((int) $team->getId(), [(int) $task->getId() => ['done' => 1.0, 'remaining' => 0.0]], $this->alice);
    }

    public function testCommentOccurrenceMustBeOfTheSameTask(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, false);
        $first = $this->persistTask($team, $type, 0, 1.0, TaskStatus::InProgress);
        $second = $this->persistTask($team, $type, 1, 1.0, TaskStatus::InProgress);
        $occurrence = SprintOccurrence::planned($sprint, $first, 1.0);
        $this->entityManager()->persist($occurrence);
        $this->entityManager()->flush();
        $content = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'x']]]]];

        $comment = new Comment($first, $this->alice, $content, $occurrence);
        self::assertSame($occurrence, $comment->getSprintOccurrence());
        self::assertNull((new Comment($first, $this->alice, $content))->getSprintOccurrence());

        $this->expectException(\InvalidArgumentException::class);
        new Comment($second, $this->alice, $content, $occurrence);
    }

    /**
     * @param list<SprintClosingValidationItem> $items
     *
     * @return array<int, SprintClosingValidationItem>
     */
    private function byTask(array $items): array
    {
        $byTask = [];
        foreach ($items as $item) {
            $byTask[(int) $item->occurrence->getTask()->getId()] = $item;
        }

        return $byTask;
    }

    private function preparation(): SprintClosingPreparation
    {
        /** @var SprintClosingPreparation */
        return static::getContainer()->get('test.'.SprintClosingPreparation::class);
    }

    private function recording(): SprintClosingRecording
    {
        /** @var SprintClosingRecording */
        return static::getContainer()->get('test.'.SprintClosingRecording::class);
    }

    private function occurrences(): SprintOccurrenceRepository
    {
        /** @var SprintOccurrenceRepository */
        return static::getContainer()->get(SprintOccurrenceRepository::class);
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
        $team = new Team('Closing comment team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Closing comment type '.$this->suffix.' '.bin2hex(random_bytes(3)));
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
        $project = new Project('Closing comment project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task('Closing comment task '.$position, $project, $team, $type, $this->alice);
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
