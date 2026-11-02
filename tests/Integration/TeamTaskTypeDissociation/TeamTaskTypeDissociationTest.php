<?php

namespace App\Tests\Integration\TeamTaskTypeDissociation;

use App\Domain\TaskType\Exception\InvalidReplacementTaskTypeException;
use App\Domain\TaskType\Exception\NotTeamMemberException;
use App\Domain\TaskType\Exception\TaskTypeStillUsedByTeamTasksException;
use App\Domain\TaskType\ReassignmentScope;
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
use App\Service\TaskType\TeamTaskTypeAssociation;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 024: dissociating a type from a team while reassigning its tasks
 * (App\Service\TaskType\TeamTaskTypeAssociation::dissociate()).
 *
 * Contract:
 * - dissociate(Team $team, TaskType $taskType, Developer $actor, ?TaskType $replacement = null,
 *   ?App\Domain\TaskType\ReassignmentScope $scope = null): void
 *   - App\Domain\TaskType\ReassignmentScope: string-backed enum, All = 'all', Unfinished = 'unfinished'.
 *   - Without replacement (null, null) the TASK 022 behaviour is kept: no-op when not
 *     associated, TaskTypeStillUsedByTeamTasksException while tasks of the team use the type.
 *   - With a replacement and a scope, the tasks of $team using $taskType are moved to the
 *     replacement type, then the association is removed (one transaction, flushed):
 *     - All: every task of the team (To do, In progress, Done, archived ones included);
 *     - Unfinished: only To do / In progress tasks (archived ones included); Done tasks keep
 *       the old type.
 *     Tasks and associations of other teams are untouched; the old type itself is kept.
 *   - Sprint history is untouched: SprintOccurrence::getTypeAtEntry() keeps the original type.
 *   - The rules of the (team, replacement) association apply immediately: approvals are kept
 *     and re-evaluated (App\Service\Task\ReadyForWork::isReady(), TASK 023).
 *   - Throws (all \DomainException, nothing changed: no task reassigned, association kept):
 *     - NotTeamMemberException when $actor is not a member of $team;
 *     - App\Domain\TaskType\Exception\InvalidReplacementTaskTypeException when the replacement
 *       is the dissociated type itself, is soft-deleted, or is not associated with $team.
 *   - All-or-nothing: if anything fails while reassigning, nothing is changed.
 *
 * Fetched with self::getContainer()->get(...): TeamTaskTypeAssociation and ReadyForWork must be
 * available in the test container.
 */
final class TeamTaskTypeDissociationTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private TeamTaskTypeAssociation $association;
    private string $suffix;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->association = self::getContainer()->get(TeamTaskTypeAssociation::class);
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testReassignmentScopeValues(): void
    {
        self::assertSame(['all', 'unfinished'], array_map(static fn (ReassignmentScope $s): string => $s->value, ReassignmentScope::cases()));
        self::assertSame(ReassignmentScope::All, ReassignmentScope::from('all'));
        self::assertSame(ReassignmentScope::Unfinished, ReassignmentScope::from('unfinished'));
    }

    public function testScopeAllMovesEveryTaskOfTheTeamAndRemovesTheAssociation(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core', $alice);
        $platform = $this->persistTeam('Platform', $alice);
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($core, $old);
        $this->persistAssociation($core, $replacement, 1, false);
        $this->persistAssociation($platform, $old, 3, false);
        $todo = $this->persistTask($core, $old, $alice);
        $inProgress = $this->persistTask($core, $old, $alice);
        $done = $this->persistTask($core, $old, $alice);
        $archivedDone = $this->persistTask($core, $old, $alice, true);
        $archivedTodo = $this->persistTask($core, $old, $alice, true);
        $otherTeam = $this->persistTask($platform, $old, $alice);
        $this->setTaskStatus($inProgress, 'in_progress');
        $this->setTaskStatus($done, 'done');
        $this->setTaskStatus($archivedDone, 'done');
        [$core, $old, $replacement, $alice] = $this->reload($core, $old, $replacement, $alice);

        $this->association->dissociate($core, $old, $alice, $replacement, ReassignmentScope::All);

        foreach ([$todo, $inProgress, $done, $archivedDone, $archivedTodo] as $task) {
            self::assertSame($replacement->getId(), $this->typeIdOf($task));
        }
        self::assertSame($old->getId(), $this->typeIdOf($otherTeam));
        self::assertSame([$replacement->getId()], $this->associatedTypeIds($core));
        self::assertSame(['required_approvals' => 1, 'story_points_required' => false], $this->rules($core, $replacement));
        self::assertSame(['required_approvals' => 3, 'story_points_required' => false], $this->rules($platform, $old));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM task_type WHERE id = ? AND deleted_at IS NULL', [$old->getId()]));
        self::assertSame(['done', 'done', 'in_progress', 'todo', 'todo'], $this->statusesOf($todo, $inProgress, $done, $archivedDone, $archivedTodo), 'statuses unchanged');

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Task::class, $done->getId());
        self::assertNotNull($reloaded);
        self::assertSame($replacement->getId(), $reloaded->getType()->getId());
    }

    public function testScopeUnfinishedLeavesDoneTasksOnTheOldType(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core', $alice);
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($team, $old);
        $this->persistAssociation($team, $replacement);
        $todo = $this->persistTask($team, $old, $alice);
        $inProgress = $this->persistTask($team, $old, $alice);
        $done = $this->persistTask($team, $old, $alice);
        $archivedInProgress = $this->persistTask($team, $old, $alice, true);
        $archivedDone = $this->persistTask($team, $old, $alice, true);
        $this->setTaskStatus($inProgress, 'in_progress');
        $this->setTaskStatus($done, 'done');
        $this->setTaskStatus($archivedInProgress, 'in_progress');
        $this->setTaskStatus($archivedDone, 'done');
        [$team, $old, $replacement, $alice] = $this->reload($team, $old, $replacement, $alice);

        $this->association->dissociate($team, $old, $alice, $replacement, ReassignmentScope::Unfinished);

        self::assertSame($replacement->getId(), $this->typeIdOf($todo));
        self::assertSame($replacement->getId(), $this->typeIdOf($inProgress));
        self::assertSame($replacement->getId(), $this->typeIdOf($archivedInProgress));
        self::assertSame($old->getId(), $this->typeIdOf($done));
        self::assertSame($old->getId(), $this->typeIdOf($archivedDone));
        self::assertSame([$replacement->getId()], $this->associatedTypeIds($team));
    }

    public function testSprintHistoryKeepsTheOriginalType(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core', $alice);
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($team, $old);
        $this->persistAssociation($team, $replacement);
        $task = $this->persistTask($team, $old, $alice);
        $sprint = new Sprint($team, 1, 'Sprint 1 - '.$this->suffix);
        $occurrence = SprintOccurrence::planned($sprint, $task, null);
        $this->entityManager->persist($sprint);
        $this->entityManager->persist($occurrence);
        $this->entityManager->flush();

        $this->association->dissociate($team, $old, $alice, $replacement, ReassignmentScope::All);

        self::assertSame($replacement->getId(), $this->typeIdOf($task));
        self::assertSame(
            $old->getId(),
            (int) $this->connection->fetchOne('SELECT type_at_entry_id FROM sprint_occurrence WHERE id = ?', [$occurrence->getId()]),
        );
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(SprintOccurrence::class, $occurrence->getId());
        self::assertNotNull($reloaded);
        self::assertSame($old->getId(), $reloaded->getTypeAtEntry()->getId());
        self::assertSame($replacement->getId(), $reloaded->getTask()->getType()->getId());
    }

    public function testTheReplacementRulesApplyImmediatelyAndApprovalsAreKept(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $team = $this->persistTeam('Core', $alice);
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($team, $old, 0);
        $this->persistAssociation($team, $replacement, 2);
        $oneApproval = $this->persistTask($team, $old, $alice);
        $twoApprovals = $this->persistTask($team, $old, $alice);
        $oneApproval->approve($bob);
        $twoApprovals->approve($bob);
        $twoApprovals->approve($carol);
        $this->entityManager->flush();
        self::assertTrue($this->readyForWork()->isReady($oneApproval), 'precondition: 0 approval required by the old association');
        self::assertTrue($this->readyForWork()->isReady($twoApprovals));

        $this->association->dissociate($team, $old, $alice, $replacement, ReassignmentScope::All);

        $this->entityManager->clear();
        $oneApproval = $this->entityManager->find(Task::class, $oneApproval->getId());
        $twoApprovals = $this->entityManager->find(Task::class, $twoApprovals->getId());
        self::assertNotNull($oneApproval);
        self::assertNotNull($twoApprovals);
        self::assertSame($replacement->getId(), $oneApproval->getType()->getId());
        self::assertSame(1, $oneApproval->countApprovals());
        self::assertSame(2, $twoApprovals->countApprovals());
        self::assertSame(['bob@example.com', 'carol@example.com'], array_map(static fn (Developer $d): string => $d->getEmail(), $twoApprovals->getApprovers()));
        self::assertFalse($this->readyForWork()->isReady($oneApproval), '2 approvals now required');
        self::assertTrue($this->readyForWork()->isReady($twoApprovals));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function taskStates(): iterable
    {
        yield 'active task' => [false];
        yield 'archived task' => [true];
    }

    #[DataProvider('taskStates')]
    public function testWithoutReplacementTheDissociationIsStillRefused(bool $archived): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core', $alice);
        $old = $this->persistType('Old');
        $other = $this->persistType('Other');
        $this->persistAssociation($team, $old);
        $this->persistAssociation($team, $other);
        $task = $this->persistTask($team, $old, $alice, $archived);

        try {
            $this->association->dissociate($team, $old, $alice);
            self::fail('TaskTypeStillUsedByTeamTasksException expected');
        } catch (TaskTypeStillUsedByTeamTasksException) {
        }

        self::assertSame($old->getId(), $this->typeIdOf($task));
        self::assertSame($this->sortedIds($old, $other), $this->associatedTypeIds($team));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidReplacements(): iterable
    {
        yield 'the dissociated type itself' => ['same'];
        yield 'type not associated with any team' => ['unassociated'];
        yield 'type associated with another team only' => ['other team'];
        yield 'soft-deleted type' => ['deleted'];
    }

    #[DataProvider('invalidReplacements')]
    public function testAnInvalidReplacementIsRefusedAndNothingChanges(string $case): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core', $alice);
        $platform = $this->persistTeam('Platform', $alice);
        $old = $this->persistType('Old');
        $kept = $this->persistType('Kept');
        $this->persistAssociation($team, $old, 1, false);
        $this->persistAssociation($team, $kept);
        $task = $this->persistTask($team, $old, $alice);
        $replacement = match ($case) {
            'same' => $old,
            'unassociated' => $this->persistType('Unassociated'),
            'other team' => $this->persistAssociation($platform, $this->persistType('Elsewhere'))->getTaskType(),
            'deleted' => $this->persistAssociation($team, $this->persistType('Deleted'))->getTaskType(),
        };
        if ('deleted' === $case) {
            $replacement->markAsDeleted();
            $this->entityManager->flush();
        }
        $associationsBefore = $this->associatedTypeIds($team);

        try {
            $this->association->dissociate($team, $old, $alice, $replacement, ReassignmentScope::All);
            self::fail('InvalidReplacementTaskTypeException expected');
        } catch (InvalidReplacementTaskTypeException $e) {
            self::assertInstanceOf(\DomainException::class, $e);
        }

        self::assertSame($old->getId(), $this->typeIdOf($task));
        self::assertSame($associationsBefore, $this->associatedTypeIds($team));
        self::assertSame(['required_approvals' => 1, 'story_points_required' => false], $this->rules($team, $old));
    }

    public function testANonMemberCannotDissociateWithReassignment(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $alice);
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($team, $old);
        $this->persistAssociation($team, $replacement);
        $task = $this->persistTask($team, $old, $alice);

        try {
            $this->association->dissociate($team, $old, $dave, $replacement, ReassignmentScope::All);
            self::fail('NotTeamMemberException expected');
        } catch (NotTeamMemberException) {
        }

        self::assertSame($old->getId(), $this->typeIdOf($task));
        self::assertSame($this->sortedIds($old, $replacement), $this->associatedTypeIds($team));
    }

    public function testAFailureDuringReassignmentChangesNothing(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core', $alice);
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($team, $old);
        $this->persistAssociation($team, $replacement);
        $first = $this->persistTask($team, $old, $alice);
        $second = $this->persistTask($team, $old, $alice);
        $third = $this->persistTask($team, $old, $alice);
        // Makes the reassignment of the last task fail at database level (DDL rolled back with
        // the test transaction).
        $function = 'kanbai_test_refuse_reassignment_'.$this->suffix;
        $this->connection->executeStatement(\sprintf(
            'CREATE FUNCTION %s() RETURNS trigger AS $$ BEGIN IF NEW.id = %d AND NEW.type_id <> OLD.type_id THEN RAISE EXCEPTION \'refused by test\'; END IF; RETURN NEW; END $$ LANGUAGE plpgsql',
            $function,
            $third->getId(),
        ));
        $this->connection->executeStatement(\sprintf('CREATE TRIGGER %1$s BEFORE UPDATE ON task FOR EACH ROW EXECUTE FUNCTION %1$s()', $function));

        try {
            $this->association->dissociate($team, $old, $alice, $replacement, ReassignmentScope::All);
            self::fail('the reassignment was expected to fail');
        } catch (\Throwable $e) {
            self::assertStringContainsString('refused by test', $e->getMessage());
        }

        self::assertSame($old->getId(), $this->typeIdOf($first));
        self::assertSame($old->getId(), $this->typeIdOf($second));
        self::assertSame($old->getId(), $this->typeIdOf($third));
        self::assertSame($this->sortedIds($old, $replacement), $this->associatedTypeIds($team));
    }

    // ---------------------------------------------------------------- helpers

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = self::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, 'S3cret-password!');
    }

    private function persistTeam(string $name, Developer ...$members): Team
    {
        $team = new Team($name);
        foreach ($members as $member) {
            $team->addMember($member);
        }
        $this->entityManager->persist($team);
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

    private function persistAssociation(Team $team, TaskType $type, int $requiredApprovals = 2, bool $storyPointsRequired = true): TeamTaskType
    {
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $association->changeStoryPointsRequired($storyPointsRequired);
        $this->entityManager->persist($association);
        $this->entityManager->flush();

        return $association;
    }

    private function persistTask(Team $team, TaskType $type, Developer $creator, bool $archived = false): Task
    {
        $project = new Project('Project '.bin2hex(random_bytes(6)));
        $task = new Task('A task', $project, $team, $type, $creator);
        if ($archived) {
            $task->archive();
        }
        $this->entityManager->persist($project);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return $task;
    }

    /** No status setter yet: written in the database (entities must then be reloaded). */
    private function setTaskStatus(Task $task, string $status): void
    {
        $this->connection->executeStatement('UPDATE task SET status = ? WHERE id = ?', [$status, $task->getId()]);
    }

    /**
     * Clears the entity manager and returns managed copies of the given entities.
     *
     * @template T of object
     *
     * @param T ...$entities
     *
     * @return list<T>
     */
    private function reload(object ...$entities): array
    {
        $this->entityManager->clear();
        $reloaded = [];
        foreach ($entities as $entity) {
            $copy = $this->entityManager->find($entity::class, $entity->getId());
            self::assertNotNull($copy);
            $reloaded[] = $copy;
        }

        return $reloaded;
    }

    private function typeIdOf(Task $task): int
    {
        return (int) $this->connection->fetchOne('SELECT type_id FROM task WHERE id = ?', [$task->getId()]);
    }

    /**
     * @return list<string> statuses read from the database, sorted
     */
    private function statusesOf(Task ...$tasks): array
    {
        $statuses = array_map(fn (Task $task): string => (string) $this->connection->fetchOne('SELECT status FROM task WHERE id = ?', [$task->getId()]), $tasks);
        sort($statuses);

        return $statuses;
    }

    /**
     * @return list<int>
     */
    private function associatedTypeIds(Team $team): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT task_type_id FROM team_task_type WHERE team_id = ? ORDER BY task_type_id',
            [$team->getId()],
        ));
    }

    /**
     * @return list<int>
     */
    private function sortedIds(TaskType ...$types): array
    {
        $ids = array_map(static fn (TaskType $type): int => (int) $type->getId(), $types);
        sort($ids);

        return $ids;
    }

    /**
     * @return array{required_approvals: int, story_points_required: bool}
     */
    private function rules(Team $team, TaskType $type): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT required_approvals, story_points_required FROM team_task_type WHERE team_id = ? AND task_type_id = ?',
            [$team->getId(), $type->getId()],
        );
        self::assertIsArray($row);

        return ['required_approvals' => (int) $row['required_approvals'], 'story_points_required' => (bool) $row['story_points_required']];
    }

    private function readyForWork(): ReadyForWork
    {
        return self::getContainer()->get(ReadyForWork::class);
    }
}
