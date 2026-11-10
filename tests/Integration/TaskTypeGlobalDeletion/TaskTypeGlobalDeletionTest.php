<?php

namespace App\Tests\Integration\TaskTypeGlobalDeletion;

use App\Domain\TaskType\Exception\InvalidReplacementTaskTypeException;
use App\Domain\TaskType\TaskTypeDeletionImpact;
use App\Domain\TaskType\TaskTypeDeletionImpactTeam;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Repository\TeamTaskTypeRepository;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Task\ReadyForWork;
use App\Service\TaskType\TaskTypeGlobalDeletion;
use App\Service\TaskType\TaskTypeManagement;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 025: global deletion of a task type with reassignment of all its tasks
 * (App\Service\TaskType\TaskTypeGlobalDeletion).
 *
 * Contract:
 * - impact(TaskType $taskType): App\Domain\TaskType\TaskTypeDeletionImpact
 *   - TaskTypeDeletionImpact: final readonly value object with public properties
 *     `int $taskCount` (every task using the type: all teams, To do / In progress / Done,
 *     archived ones included) and `list<TaskTypeDeletionImpactTeam> $teams` (TASK 128: teams
 *     associated with the type OR having tasks of it, archived ones included, ordered by name
 *     then id; App\Domain\TaskType\TaskTypeDeletionImpactTeam: final readonly, public
 *     `Team $team`, `bool $associated`, `int $taskCount`).
 * - deleteWithReassignment(TaskType $taskType, TaskType $replacement): void (one transaction,
 *   flushed):
 *   - every task using $taskType (every team, every status, archived ones included) is moved
 *     to $replacement (Task::reassignType()); statuses unchanged;
 *   - every team associated with $taskType (archived teams included) or having tasks of it
 *     gets $replacement associated when missing, with the default rules (2 required
 *     approvals, story points required); existing associations of $replacement keep their
 *     rules; other teams are untouched;
 *   - every association of $taskType is removed, then $taskType is soft-deleted (row kept,
 *     isDeleted() true): it disappears from TaskTypeManagement::list() and from
 *     TeamTaskTypeRepository::findTypesForTeam();
 *   - the rules of the (team, replacement) association apply immediately: approvals are kept
 *     (count unchanged) and ReadyForWork::isReady() re-evaluates them on the fly;
 *   - sprint history untouched: SprintOccurrence::getTypeAtEntry() keeps $taskType;
 *   - throws App\Domain\TaskType\Exception\InvalidReplacementTaskTypeException (a
 *     \DomainException) when $replacement is $taskType itself or is soft-deleted: nothing
 *     changed;
 *   - all-or-nothing: if anything fails while reassigning, nothing is changed.
 *
 * Fetched with self::getContainer()->get(TaskTypeGlobalDeletion::class): the service must be
 * available in the test container (alias test.App\Service\TaskType\TaskTypeGlobalDeletion).
 */
final class TaskTypeGlobalDeletionTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private TaskTypeGlobalDeletion $deletion;
    private string $suffix;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->deletion = self::getContainer()->get(TaskTypeGlobalDeletion::class);
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ---------------------------------------------------------------- impact

    public function testImpactCountsEveryTaskAndListsTheConcernedTeams(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $zulu = $this->persistTeam('Zulu');
        $alpha = $this->persistTeam('Alpha');
        $archived = $this->persistTeam('Mike', true);
        $notAssociated = $this->persistTeam('Bravo');
        $old = $this->persistType('Old');
        $other = $this->persistType('Other');
        $this->persistAssociation($zulu, $old);
        $this->persistAssociation($alpha, $old);
        $this->persistAssociation($archived, $old);
        $this->persistAssociation($notAssociated, $other);
        $this->persistTask($zulu, $old, $alice);
        $this->setTaskStatus($this->persistTask($alpha, $old, $alice), 'in_progress');
        $this->setTaskStatus($this->persistTask($alpha, $old, $alice, true), 'done');
        $this->persistTask($archived, $old, $alice, true);
        $this->persistTask($notAssociated, $old, $alice);
        $this->persistTask($notAssociated, $other, $alice);
        [$old] = $this->reload($old);

        $impact = $this->deletion->impact($old);

        self::assertInstanceOf(TaskTypeDeletionImpact::class, $impact);
        self::assertSame(5, $impact->taskCount);
        self::assertSame(
            [
                [$alpha->getId(), true, 2],
                [$notAssociated->getId(), false, 1],
                [$archived->getId(), true, 1],
                [$zulu->getId(), true, 1],
            ],
            array_map(
                static fn (TaskTypeDeletionImpactTeam $entry): array => [$entry->team->getId(), $entry->associated, $entry->taskCount],
                $impact->teams,
            ),
        );
    }

    public function testImpactOfAnUnusedType(): void
    {
        $type = $this->persistType('Unused');

        $impact = $this->deletion->impact($type);

        self::assertSame(0, $impact->taskCount);
        self::assertSame([], $impact->teams);
    }

    // ---------------------------------------------------------------- deletion

    public function testEveryTaskIsReassignedAndTheTypeIsSoftDeleted(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $other = $this->persistType('Other');
        $this->persistAssociation($core, $old);
        $this->persistAssociation($platform, $old);
        $this->persistAssociation($core, $other);
        $todo = $this->persistTask($core, $old, $alice);
        $inProgress = $this->persistTask($core, $old, $alice);
        $done = $this->persistTask($platform, $old, $alice);
        $archivedDone = $this->persistTask($platform, $old, $alice, true);
        $archivedTodo = $this->persistTask($core, $old, $alice, true);
        $untouched = $this->persistTask($core, $other, $alice);
        $this->setTaskStatus($inProgress, 'in_progress');
        $this->setTaskStatus($done, 'done');
        $this->setTaskStatus($archivedDone, 'done');
        [$old, $replacement] = $this->reload($old, $replacement);
        $typeCount = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM task_type');

        $this->deletion->deleteWithReassignment($old, $replacement);

        foreach ([$todo, $inProgress, $done, $archivedDone, $archivedTodo] as $task) {
            self::assertSame($replacement->getId(), $this->typeIdOf($task));
        }
        self::assertSame($other->getId(), $this->typeIdOf($untouched));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM task WHERE type_id = ?', [$old->getId()]));
        self::assertSame(['done', 'done', 'in_progress', 'todo', 'todo'], $this->statusesOf($todo, $inProgress, $done, $archivedDone, $archivedTodo), 'statuses unchanged');

        // Soft delete: the row is kept.
        self::assertSame($typeCount, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM task_type'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM team_task_type WHERE task_type_id = ?', [$old->getId()]));
        $this->entityManager->clear();
        $reloadedOld = $this->entityManager->find(TaskType::class, $old->getId());
        self::assertNotNull($reloadedOld);
        self::assertTrue($reloadedOld->isDeleted());
        self::assertSame('Old '.$this->suffix, $reloadedOld->getName());
        $reloadedReplacement = $this->entityManager->find(TaskType::class, $replacement->getId());
        self::assertNotNull($reloadedReplacement);
        self::assertFalse($reloadedReplacement->isDeleted());
        $reloadedTask = $this->entityManager->find(Task::class, $archivedDone->getId());
        self::assertNotNull($reloadedTask);
        self::assertSame($replacement->getId(), $reloadedTask->getType()->getId());

        // Removed from the active catalogue.
        $listed = array_map(static fn (TaskType $type): ?int => $type->getId(), self::getContainer()->get(TaskTypeManagement::class)->list());
        self::assertNotContains($old->getId(), $listed);
        self::assertContains($replacement->getId(), $listed);
        $coreTypes = array_map(static fn (TaskType $type): ?int => $type->getId(), $this->teamTaskTypes()->findTypesForTeam($this->entityManager->find(Team::class, $core->getId())));
        self::assertSame($this->sortedByName($other, $replacement), $coreTypes);
    }

    public function testTheReplacementIsAssociatedWithEveryConcernedTeamWithDefaultRules(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $associatedOnly = $this->persistTeam('Associated only');
        $alreadyHasReplacement = $this->persistTeam('Already has replacement');
        $archived = $this->persistTeam('Archived', true);
        $tasksOnly = $this->persistTeam('Tasks only');
        $unrelated = $this->persistTeam('Unrelated');
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $other = $this->persistType('Other');
        $this->persistAssociation($associatedOnly, $old, 0, false);
        $this->persistAssociation($alreadyHasReplacement, $old, 4, true);
        $this->persistAssociation($alreadyHasReplacement, $replacement, 1, false);
        $this->persistAssociation($archived, $old, 3, false);
        $this->persistAssociation($unrelated, $other, 1, false);
        $this->persistTask($alreadyHasReplacement, $old, $alice);
        $this->persistTask($archived, $old, $alice, true);
        // Tasks of the type in a team the type is not (or no longer) associated with.
        $this->persistTask($tasksOnly, $old, $alice);
        [$old, $replacement] = $this->reload($old, $replacement);

        $this->deletion->deleteWithReassignment($old, $replacement);

        $defaults = ['required_approvals' => 2, 'story_points_required' => true];
        self::assertSame([$replacement->getId()], $this->associatedTypeIds($associatedOnly));
        self::assertSame($defaults, $this->rules($associatedOnly, $replacement), 'default rules, not those of the deleted type');
        self::assertSame([$replacement->getId()], $this->associatedTypeIds($alreadyHasReplacement));
        self::assertSame(['required_approvals' => 1, 'story_points_required' => false], $this->rules($alreadyHasReplacement, $replacement), 'existing rules kept');
        self::assertSame([$replacement->getId()], $this->associatedTypeIds($archived));
        self::assertSame($defaults, $this->rules($archived, $replacement));
        self::assertSame([$replacement->getId()], $this->associatedTypeIds($tasksOnly));
        self::assertSame($defaults, $this->rules($tasksOnly, $replacement));
        self::assertSame([$other->getId()], $this->associatedTypeIds($unrelated));
        self::assertSame(['required_approvals' => 1, 'story_points_required' => false], $this->rules($unrelated, $other));
        self::assertSame(4, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM team_task_type WHERE task_type_id = ?', [$replacement->getId()]));
        self::assertTrue($this->isArchived($archived), 'the archived team stays archived');
    }

    public function testAFreeTypeIsDeletedWithAReplacement(): void
    {
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');

        $this->deletion->deleteWithReassignment($old, $replacement);

        $this->entityManager->clear();
        self::assertTrue($this->entityManager->find(TaskType::class, $old->getId())?->isDeleted());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM team_task_type WHERE task_type_id = ?', [$replacement->getId()]));
    }

    public function testSprintHistoryKeepsTheOriginalType(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($team, $old);
        $task = $this->persistTask($team, $old, $alice);
        $sprint = new Sprint($team, 1, 'Sprint 1 - '.$this->suffix);
        $occurrence = SprintOccurrence::planned($sprint, $task, null);
        $this->entityManager->persist($sprint);
        $this->entityManager->persist($occurrence);
        $this->entityManager->flush();

        $this->deletion->deleteWithReassignment($old, $replacement);

        self::assertSame($replacement->getId(), $this->typeIdOf($task));
        self::assertSame(
            $old->getId(),
            (int) $this->connection->fetchOne('SELECT type_at_entry_id FROM sprint_occurrence WHERE id = ?', [$occurrence->getId()]),
        );
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(SprintOccurrence::class, $occurrence->getId());
        self::assertNotNull($reloaded);
        self::assertSame($old->getId(), $reloaded->getTypeAtEntry()->getId());
        self::assertTrue($reloaded->getTypeAtEntry()->isDeleted());
        self::assertSame($replacement->getId(), $reloaded->getTask()->getType()->getId());
    }

    public function testTheReplacementRulesApplyImmediatelyAndApprovalsAreKept(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $strict = $this->persistTeam('Strict');
        $lenient = $this->persistTeam('Lenient');
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($strict, $old, 0);
        $this->persistAssociation($lenient, $old, 3);
        $this->persistAssociation($lenient, $replacement, 1);
        // Strict: the replacement gets associated with the default rules (2 approvals).
        $oneApproval = $this->persistTask($strict, $old, $alice);
        $twoApprovals = $this->persistTask($strict, $old, $alice);
        // Lenient: the existing association of the replacement requires 1 approval.
        $lenientTask = $this->persistTask($lenient, $old, $alice);
        $oneApproval->approve($bob);
        $twoApprovals->approve($bob);
        $twoApprovals->approve($carol);
        $lenientTask->approve($bob);
        $this->entityManager->flush();
        self::assertTrue($this->readyForWork()->isReady($oneApproval), 'precondition: 0 approval required by the old association');
        self::assertFalse($this->readyForWork()->isReady($lenientTask), 'precondition: 3 approvals required by the old association');

        $this->deletion->deleteWithReassignment($old, $replacement);

        $this->entityManager->clear();
        $oneApproval = $this->entityManager->find(Task::class, $oneApproval->getId());
        $twoApprovals = $this->entityManager->find(Task::class, $twoApprovals->getId());
        $lenientTask = $this->entityManager->find(Task::class, $lenientTask->getId());
        self::assertNotNull($oneApproval);
        self::assertNotNull($twoApprovals);
        self::assertNotNull($lenientTask);
        self::assertSame($replacement->getId(), $oneApproval->getType()->getId());
        self::assertSame(1, $oneApproval->countApprovals());
        self::assertSame(2, $twoApprovals->countApprovals());
        self::assertSame(1, $lenientTask->countApprovals());
        self::assertSame(['bob@example.com', 'carol@example.com'], array_map(static fn (Developer $d): string => $d->getEmail(), $twoApprovals->getApprovers()));
        self::assertFalse($this->readyForWork()->isReady($oneApproval), '2 approvals now required (default rules)');
        self::assertTrue($this->readyForWork()->isReady($twoApprovals));
        self::assertTrue($this->readyForWork()->isReady($lenientTask), '1 approval now required');
    }

    // ---------------------------------------------------------------- refusals

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidReplacements(): iterable
    {
        yield 'the deleted type itself' => ['same'];
        yield 'soft-deleted type' => ['deleted'];
    }

    #[DataProvider('invalidReplacements')]
    public function testAnInvalidReplacementIsRefusedAndNothingChanges(string $case): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $old = $this->persistType('Old');
        $this->persistAssociation($team, $old, 1, false);
        $task = $this->persistTask($team, $old, $alice);
        $replacement = 'same' === $case ? $old : $this->persistType('Deleted');
        if ('deleted' === $case) {
            $replacement->markAsDeleted();
            $this->entityManager->flush();
        }

        try {
            $this->deletion->deleteWithReassignment($old, $replacement);
            self::fail('InvalidReplacementTaskTypeException expected');
        } catch (InvalidReplacementTaskTypeException $e) {
            self::assertInstanceOf(\DomainException::class, $e);
        }

        self::assertSame($old->getId(), $this->typeIdOf($task));
        self::assertSame([$old->getId()], $this->associatedTypeIds($team));
        self::assertSame(['required_approvals' => 1, 'story_points_required' => false], $this->rules($team, $old));
        self::assertTrue($this->isActive($old));
    }

    public function testAFailureDuringReassignmentChangesNothing(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($core, $old);
        $this->persistAssociation($platform, $old);
        $first = $this->persistTask($core, $old, $alice);
        $second = $this->persistTask($platform, $old, $alice);
        $third = $this->persistTask($platform, $old, $alice);
        // Makes the reassignment of one task fail at database level (DDL rolled back with the
        // test transaction).
        $function = 'kanbai_test_refuse_global_reassignment_'.$this->suffix;
        $this->connection->executeStatement(\sprintf(
            'CREATE FUNCTION %s() RETURNS trigger AS $$ BEGIN IF NEW.id = %d AND NEW.type_id <> OLD.type_id THEN RAISE EXCEPTION \'refused by test\'; END IF; RETURN NEW; END $$ LANGUAGE plpgsql',
            $function,
            $third->getId(),
        ));
        $this->connection->executeStatement(\sprintf('CREATE TRIGGER %1$s BEFORE UPDATE ON task FOR EACH ROW EXECUTE FUNCTION %1$s()', $function));

        try {
            $this->deletion->deleteWithReassignment($old, $replacement);
            self::fail('the reassignment was expected to fail');
        } catch (\Throwable $e) {
            self::assertStringContainsString('refused by test', $e->getMessage());
        }

        self::assertSame($old->getId(), $this->typeIdOf($first));
        self::assertSame($old->getId(), $this->typeIdOf($second));
        self::assertSame($old->getId(), $this->typeIdOf($third));
        self::assertSame([$old->getId()], $this->associatedTypeIds($core));
        self::assertSame([$old->getId()], $this->associatedTypeIds($platform));
        self::assertTrue($this->isActive($old));
    }

    // ---------------------------------------------------------------- helpers

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = self::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, 'S3cret-password!');
    }

    /** Team names get a random suffix so that they never collide with other teams. */
    private function persistTeam(string $name, bool $archived = false): Team
    {
        $team = new Team($name.' '.$this->suffix);
        if ($archived) {
            $team->archive();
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

    private function isActive(TaskType $type): bool
    {
        return 1 === (int) $this->connection->fetchOne('SELECT COUNT(*) FROM task_type WHERE id = ? AND deleted_at IS NULL', [$type->getId()]);
    }

    private function isArchived(Team $team): bool
    {
        return (bool) $this->connection->fetchOne('SELECT archived FROM team WHERE id = ?', [$team->getId()]);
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
     * @return list<int|null> ids ordered by name
     */
    private function sortedByName(TaskType ...$types): array
    {
        usort($types, static fn (TaskType $a, TaskType $b): int => [$a->getName(), $a->getId()] <=> [$b->getName(), $b->getId()]);

        return array_map(static fn (TaskType $type): ?int => $type->getId(), $types);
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

    private function teamTaskTypes(): TeamTaskTypeRepository
    {
        $repository = $this->entityManager->getRepository(TeamTaskType::class);
        self::assertInstanceOf(TeamTaskTypeRepository::class, $repository);

        return $repository;
    }

    private function readyForWork(): ReadyForWork
    {
        return self::getContainer()->get(ReadyForWork::class);
    }
}
