<?php

namespace App\Tests\Integration\TaskTeamChange;

use App\Domain\Task\Exception\InvalidTaskTeamException;
use App\Domain\Task\Exception\InvalidTaskTypeException;
use App\Domain\Task\Exception\TaskLockedInActiveSprintException;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Task\ReadyForWork;
use App\Service\Task\TaskTeamChange;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 032: changing the team of a task (App\Service\Task\TaskTeamChange).
 *
 * Contract:
 * - TaskTeamChange::move(Task $task, Team $newTeam, ?TaskType $newType, Developer $actor): void --
 *   moves the task to $newTeam and flushes. Any developer may do it (membership not required).
 *   - The task must not take part in an ACTIVE sprint (SprintOccurrenceRepository::isInActiveSprint());
 *     a task whose sprints are all closed is in the backlog and may move.
 *   - $newTeam must be active and differ from the current team.
 *   - Type: when the current type is associated with $newTeam, $newType is optional (null keeps
 *     the current type; a given one must be associated with $newTeam and may differ). When it is
 *     not associated, $newType is required. A given $newType must be non-deleted and associated
 *     with $newTeam.
 *   - Approvals are kept (same approvers) and re-evaluated against the rules of the new
 *     (team, type) association (ReadyForWork, computed on the fly).
 *   - The task becomes first in the backlog of $newTeam: position = (minimum position of the
 *     non-archived tasks of $newTeam) - 1, or 0 when there is none; the other tasks (old and new
 *     team) keep their positions.
 *   - Project, assignees, status, story points unchanged; past sprint occurrences unchanged (their
 *     sprint still belongs to the old team, typeAtEntry and snapshot untouched).
 *   - Locks: teams by ascending id (old and new), then types, as in docs/architecture.md.
 *   Throws (all \DomainException subclasses in App\Domain\Task\Exception; nothing changed, neither
 *   in the database nor on the Task object):
 *   - TaskLockedInActiveSprintException: the task is in an active sprint (shared with TASK 031);
 *   - InvalidTaskTeamException: $newTeam archived, or the same as the current team;
 *   - InvalidTaskTypeException: $newType missing while the current type is not associated with
 *     $newTeam, or $newType deleted or not associated with $newTeam.
 *
 * Fetched with static::getContainer()->get(...): the service must stay available in the test
 * container (used by a controller, or a public `test.` alias).
 */
final class TaskTeamChangeTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private TaskTeamChange $teamChange;
    private string $suffix;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->teamChange = self::getContainer()->get(TaskTeamChange::class);
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ---------------------------------------------------------------- moving

    public function testMovesABacklogTaskKeepingItsTypeWhenAssociated(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($core, $type, 2);
        $this->persistAssociation($platform, $type, 2);
        $task = $this->persistTask($core, $type, $alice, position: 5);
        $project = $task->getProject();
        $task->setStoryPoints(3.0);
        $task->assign($alice);
        $task->assign($bob);
        $this->entityManager->flush();

        $this->teamChange->move($task, $platform, null, $bob);

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Task::class, $task->getId());
        self::assertNotNull($reloaded);
        self::assertSame($platform->getId(), $reloaded->getTeam()->getId());
        self::assertSame($type->getId(), $reloaded->getType()->getId());
        self::assertSame($project->getId(), $reloaded->getProject()->getId());
        self::assertSame([$alice->getId(), $bob->getId()], array_map(static fn (Developer $d): ?int => $d->getId(), $reloaded->getAssignees()));
        self::assertSame(3.0, $reloaded->getStoryPoints());
        self::assertSame($alice->getId(), $reloaded->getCreator()->getId());
        self::assertSame(0, $reloaded->getBacklogPosition());
    }

    public function testAnyDeveloperMayMoveATaskWithoutBeingAMember(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $core->addMember($alice);
        $platform->addMember($alice);
        $this->entityManager->flush();
        $type = $this->persistType('Feature');
        $this->persistAssociation($core, $type, 0);
        $this->persistAssociation($platform, $type, 0);
        $task = $this->persistTask($core, $type, $alice, position: 0);

        $this->teamChange->move($task, $platform, null, $bob);

        self::assertSame($platform->getId(), $this->storedTeamId($task));
    }

    public function testAGivenAssociatedTypeMayDifferFromTheCurrentOne(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $feature = $this->persistType('Feature');
        $bug = $this->persistType('Bug');
        $this->persistAssociation($core, $feature, 0);
        $this->persistAssociation($platform, $feature, 0);
        $this->persistAssociation($platform, $bug, 0);
        $task = $this->persistTask($core, $feature, $alice, position: 0);

        $this->teamChange->move($task, $platform, $bug, $alice);

        self::assertSame($platform->getId(), $this->storedTeamId($task));
        self::assertSame($bug->getId(), $this->storedTypeId($task));
    }

    public function testATypeOfTheNewTeamIsChosenWhenTheCurrentTypeIsNotAssociated(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $feature = $this->persistType('Feature');
        $story = $this->persistType('Story');
        $this->persistAssociation($core, $feature, 0);
        $this->persistAssociation($platform, $story, 0);
        $task = $this->persistTask($core, $feature, $alice, position: 0);

        $this->teamChange->move($task, $platform, $story, $alice);

        self::assertSame($platform->getId(), $this->storedTeamId($task));
        self::assertSame($story->getId(), $this->storedTypeId($task));
    }

    public function testAMissingTypeIsRefusedWhenTheCurrentTypeIsNotAssociated(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $feature = $this->persistType('Feature');
        $story = $this->persistType('Story');
        $this->persistAssociation($core, $feature, 0);
        $this->persistAssociation($platform, $story, 0);
        $task = $this->persistTask($core, $feature, $alice, position: 7);

        $this->assertRefused(InvalidTaskTypeException::class, $task, $platform, null, $alice, $core, $feature, 7);
    }

    public function testATypeNotAssociatedWithTheNewTeamIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $feature = $this->persistType('Feature');
        $bug = $this->persistType('Bug');
        $this->persistAssociation($core, $feature, 0);
        $this->persistAssociation($core, $bug, 0);
        $this->persistAssociation($platform, $feature, 0);
        $task = $this->persistTask($core, $feature, $alice, position: 7);

        // Bug is associated with the old team only.
        $this->assertRefused(InvalidTaskTypeException::class, $task, $platform, $bug, $alice, $core, $feature, 7);
    }

    public function testADeletedTypeIsRefusedEvenIfStillAssociated(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $feature = $this->persistType('Feature');
        $story = $this->persistType('Story');
        $this->persistAssociation($core, $feature, 0);
        $this->persistAssociation($platform, $story, 0);
        $story->markAsDeleted();
        $this->entityManager->flush();
        $task = $this->persistTask($core, $feature, $alice, position: 7);

        $this->assertRefused(InvalidTaskTypeException::class, $task, $platform, $story, $alice, $core, $feature, 7);
    }

    // ---------------------------------------------------------------- team

    public function testAnArchivedTeamIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $legacy = $this->persistArchivedTeam('Legacy');
        $type = $this->persistType('Feature');
        $this->persistAssociation($core, $type, 0);
        $this->persistAssociation($legacy, $type, 0);
        $task = $this->persistTask($core, $type, $alice, position: 7);

        $this->assertRefused(InvalidTaskTeamException::class, $task, $legacy, null, $alice, $core, $type, 7);
    }

    public function testTheCurrentTeamIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($core, $type, 0);
        $task = $this->persistTask($core, $type, $alice, position: 7);

        $this->assertRefused(InvalidTaskTeamException::class, $task, $core, null, $alice, $core, $type, 7);
    }

    // ---------------------------------------------------------------- sprints

    public function testATaskInAnActiveSprintCannotMove(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($core, $type, 0);
        $this->persistAssociation($platform, $type, 0);
        $task = $this->persistTask($core, $type, $alice, position: 7);
        $sprint = new Sprint($core, 1, 'Sprint 1 '.$this->suffix);
        $this->entityManager->persist($sprint);
        $this->entityManager->persist(SprintOccurrence::planned($sprint, $task, null));
        $this->entityManager->flush();

        $this->assertRefused(TaskLockedInActiveSprintException::class, $task, $platform, null, $alice, $core, $type, 7);
    }

    public function testATaskBackInTheBacklogAfterAClosedSprintMovesAndItsHistoryIsKept(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $feature = $this->persistType('Feature');
        $story = $this->persistType('Story');
        $this->persistAssociation($core, $feature, 0);
        $this->persistAssociation($platform, $story, 0);
        $task = $this->persistTask($core, $feature, $alice, position: 7);
        $task->setStoryPoints(5.0);
        $sprint = new Sprint($core, 1, 'Sprint 1 '.$this->suffix);
        $this->entityManager->persist($sprint);
        $occurrence = SprintOccurrence::planned($sprint, $task, 2.0);
        $this->entityManager->persist($occurrence);
        $this->entityManager->flush();
        $sprint->close();
        $this->entityManager->flush();
        $before = $this->occurrenceRow($occurrence);

        $this->teamChange->move($task, $platform, $story, $alice);

        self::assertSame($platform->getId(), $this->storedTeamId($task));
        self::assertSame($story->getId(), $this->storedTypeId($task));
        self::assertSame($before, $this->occurrenceRow($occurrence));
        self::assertSame((int) $feature->getId(), (int) $before['type_at_entry_id']);
        self::assertSame((int) $core->getId(), (int) $this->connection->fetchOne('SELECT team_id FROM sprint WHERE id = ?', [$sprint->getId()]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM sprint_occurrence WHERE task_id = ?', [$task->getId()]));
    }

    // ---------------------------------------------------------------- approvals

    public function testApprovalsAreKeptAndReevaluatedWithTheRulesOfTheNewTeam(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($core, $type, 3);
        $this->persistAssociation($platform, $type, 2);
        $task = $this->persistTask($core, $type, $alice, position: 0);
        $task->approve($bob);
        $task->approve($carol);
        $this->entityManager->flush();
        $readyForWork = $this->readyForWork();
        self::assertFalse($readyForWork->isReady($task));

        $this->teamChange->move($task, $platform, null, $alice);

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Task::class, $task->getId());
        self::assertNotNull($reloaded);
        self::assertSame([$bob->getId(), $carol->getId()], array_map(static fn (Developer $d): ?int => $d->getId(), $reloaded->getApprovers()));
        self::assertTrue($readyForWork->isReady($reloaded));
    }

    public function testATaskReadyInItsOldTeamMayNoLongerBeReadyInTheNewOne(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $feature = $this->persistType('Feature');
        $story = $this->persistType('Story');
        $this->persistAssociation($core, $feature, 0);
        $this->persistAssociation($platform, $story, 3);
        $task = $this->persistTask($core, $feature, $alice, position: 0);
        $task->approve($bob);
        $this->entityManager->flush();
        $readyForWork = $this->readyForWork();
        self::assertTrue($readyForWork->isReady($task));

        // The type changes too: the approvals are still kept.
        $this->teamChange->move($task, $platform, $story, $alice);

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Task::class, $task->getId());
        self::assertNotNull($reloaded);
        self::assertSame(1, $reloaded->countApprovals());
        self::assertTrue($reloaded->hasApprovalFrom($this->entityManager->find(Developer::class, $bob->getId())));
        self::assertFalse($readyForWork->isReady($reloaded));
    }

    // ---------------------------------------------------------------- backlog position

    public function testTheTaskBecomesFirstInTheBacklogOfTheNewTeam(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($core, $type, 0);
        $this->persistAssociation($platform, $type, 0);
        $coreFirst = $this->persistTask($core, $type, $alice, position: -20);
        $task = $this->persistTask($core, $type, $alice, position: -10);
        $coreLast = $this->persistTask($core, $type, $alice, position: 30);
        $platformTop = $this->persistTask($platform, $type, $alice, position: -4);
        $platformOther = $this->persistTask($platform, $type, $alice, position: 12);
        $this->persistTask($platform, $type, $alice, position: -100, archived: true);

        $this->teamChange->move($task, $platform, null, $alice);

        self::assertSame(-5, $this->storedPosition($task));
        self::assertSame(-20, $this->storedPosition($coreFirst));
        self::assertSame(30, $this->storedPosition($coreLast));
        self::assertSame(-4, $this->storedPosition($platformTop));
        self::assertSame(12, $this->storedPosition($platformOther));
    }

    public function testTheTaskGetsPositionZeroInAnEmptyBacklog(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($core, $type, 0);
        $this->persistAssociation($platform, $type, 0);
        $task = $this->persistTask($core, $type, $alice, position: -42);
        $this->persistTask($platform, $type, $alice, position: -100, archived: true);

        $this->teamChange->move($task, $platform, null, $alice);

        self::assertSame(0, $this->storedPosition($task));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param class-string<\DomainException> $exceptionClass
     */
    private function assertRefused(string $exceptionClass, Task $task, Team $newTeam, ?TaskType $newType, Developer $actor, Team $expectedTeam, TaskType $expectedType, int $expectedPosition): void
    {
        $approvalsBefore = $task->countApprovals();

        try {
            $this->teamChange->move($task, $newTeam, $newType, $actor);
            self::fail(\sprintf('%s expected.', $exceptionClass));
        } catch (\DomainException $exception) {
            self::assertInstanceOf($exceptionClass, $exception);
        }

        self::assertSame($expectedTeam, $task->getTeam());
        self::assertSame($expectedType, $task->getType());
        self::assertSame($expectedPosition, $task->getBacklogPosition());
        self::assertSame($approvalsBefore, $task->countApprovals());
        self::assertSame($expectedTeam->getId(), $this->storedTeamId($task));
        self::assertSame($expectedType->getId(), $this->storedTypeId($task));
        self::assertSame($expectedPosition, $this->storedPosition($task));
    }

    private function readyForWork(): ReadyForWork
    {
        return self::getContainer()->get(ReadyForWork::class);
    }

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = self::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, 'S3cret-password!');
    }

    private function persistTeam(string $name): Team
    {
        $team = new Team($name);
        $this->entityManager->persist($team);
        $this->entityManager->flush();

        return $team;
    }

    private function persistArchivedTeam(string $name): Team
    {
        $team = $this->persistTeam($name);
        $sprint = new Sprint($team, 1, 'Sprint 1 - '.$name.' '.$this->suffix);
        $this->entityManager->persist($sprint);
        $this->entityManager->flush();
        $sprint->close();
        $team->archive();
        $this->entityManager->flush();

        return $team;
    }

    /** Type names get a random suffix so that they never collide with seeded or other types. */
    private function persistType(string $name): TaskType
    {
        $type = new TaskType($name.' '.$this->suffix);
        $this->entityManager->persist($type);
        $this->entityManager->flush();

        return $type;
    }

    private function persistAssociation(Team $team, TaskType $type, int $requiredApprovals): void
    {
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $this->entityManager->persist($association);
        $this->entityManager->flush();
    }

    /** Each task gets its own project (unique random name). */
    private function persistTask(Team $team, TaskType $type, Developer $creator, int $position, bool $archived = false): Task
    {
        $project = new Project('Project '.bin2hex(random_bytes(6)));
        $task = new Task('Existing', $project, $team, $type, $creator);
        $task->setBacklogPosition($position);
        if ($archived) {
            $task->archive();
        }
        $this->entityManager->persist($project);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return $task;
    }

    private function storedTeamId(Task $task): int
    {
        return (int) $this->connection->fetchOne('SELECT team_id FROM task WHERE id = ?', [$task->getId()]);
    }

    private function storedTypeId(Task $task): int
    {
        return (int) $this->connection->fetchOne('SELECT type_id FROM task WHERE id = ?', [$task->getId()]);
    }

    private function storedPosition(Task $task): int
    {
        return (int) $this->connection->fetchOne('SELECT backlog_position FROM task WHERE id = ?', [$task->getId()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function occurrenceRow(SprintOccurrence $occurrence): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM sprint_occurrence WHERE id = ?', [$occurrence->getId()]);
        self::assertIsArray($row);

        return $row;
    }
}
