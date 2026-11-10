<?php

namespace App\Tests\Integration\TaskTypeGlobalDeletion;

use App\Domain\TaskType\Exception\TaskTypeInUseException;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Service\TaskType\TaskTypeDeletion;
use App\Service\TaskType\TaskTypeGlobalDeletion;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 129: rule arbitrating TASK 021 ("the global deletion requires the type to be dissociated
 * from every team") and TASK 025 ("the replacement is associated automatically with the teams
 * missing it"). Default rule retained (product decision to be validated):
 *
 * - the dissociation is IMPLICIT in the global deletion with replacement
 *   (TaskTypeGlobalDeletion::deleteWithReassignment()): no prior dissociation is required, the
 *   associations of the deleted type are removed by the deletion itself;
 * - the automatic association of the replacement prevails (TASK 025): every concerned team
 *   (associated with the type or having tasks of it, archived teams included) which did not
 *   have the replacement gets it with the default rules (2 approvals, story points required);
 *   a team which already had it keeps its association and its rules (no duplicate);
 * - dissociation, association, reassignment and soft delete happen in ONE transaction: on
 *   success no team is left with the deleted type nor without the replacement, and if any step
 *   fails (association, dissociation or soft delete) nothing at all is changed, so no
 *   intermediate state (type dissociated but replacement missing, replacement associated but
 *   type still associated, ...) can ever be observed;
 * - a deletion WITHOUT replacement (TaskTypeDeletion) keeps the TASK 021 refusal while the type
 *   is associated with a team: the implicit dissociation only exists with a replacement.
 */
final class TaskTypeGlobalDeletionDissociationRuleTest extends KernelTestCase
{
    private const array DEFAULT_RULES = ['required_approvals' => 2, 'story_points_required' => true];
    private const array CUSTOM_RULES = ['required_approvals' => 1, 'story_points_required' => false];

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

    public function testTheGlobalDeletionDissociatesImplicitlyAndAssociatesTheReplacementInOneGo(): void
    {
        $s = $this->scenario();
        $nestingLevel = $this->connection->getTransactionNestingLevel();
        // No prior dissociation: the type is still associated with three teams.
        self::assertSame(3, $this->countAssociationsOf($s['old']), 'precondition');

        $this->deletion->deleteWithReassignment($s['old'], $s['replacement']);

        self::assertSame($nestingLevel, $this->connection->getTransactionNestingLevel(), 'the transaction is closed');
        // Implicit dissociation: the deleted type is associated with no team any more.
        self::assertSame(0, $this->countAssociationsOf($s['old']));
        // Automatic association of the replacement where it was missing, default rules.
        foreach (['associatedOnly', 'archived', 'tasksOnly'] as $key) {
            self::assertSame([$s['replacement']->getId()], $this->associatedTypeIds($s[$key]), $key);
            self::assertSame(self::DEFAULT_RULES, $this->rules($s[$key], $s['replacement']), $key);
        }
        // Existing association of the replacement kept, with its rules, not duplicated.
        self::assertSame([$s['replacement']->getId()], $this->associatedTypeIds($s['alreadyHasReplacement']));
        self::assertSame(self::CUSTOM_RULES, $this->rules($s['alreadyHasReplacement'], $s['replacement']));
        // Unrelated team untouched.
        self::assertSame([$s['other']->getId()], $this->associatedTypeIds($s['unrelated']));
        self::assertSame(self::CUSTOM_RULES, $this->rules($s['unrelated'], $s['other']));
        self::assertSame(4, $this->countAssociationsOf($s['replacement']));
        // Every task reassigned, the type soft-deleted.
        foreach ($s['tasks'] as $task) {
            self::assertSame($s['replacement']->getId(), $this->typeIdOf($task));
        }
        self::assertFalse($this->isActive($s['old']));
        self::assertTrue($this->isActive($s['replacement']));
        // No intermediate state: every team which had the type or its tasks now has the replacement.
        foreach ($s['concerned'] as $team) {
            self::assertNotContains($s['old']->getId(), $this->associatedTypeIds($team));
            self::assertContains($s['replacement']->getId(), $this->associatedTypeIds($team));
        }
    }

    /**
     * Each case makes one step of the deletion fail at database level (DDL rolled back with the
     * test transaction).
     *
     * @return iterable<string, array{string}>
     */
    public static function failingSteps(): iterable
    {
        yield 'automatic association of the replacement' => ['association'];
        yield 'implicit dissociation of the deleted type' => ['dissociation'];
        yield 'soft delete of the type' => ['soft_delete'];
    }

    #[DataProvider('failingSteps')]
    public function testAFailureAtAnyStepLeavesNoIntermediateState(string $step): void
    {
        $s = $this->scenario();
        [$table, $event, $condition, $returned] = match ($step) {
            'association' => ['team_task_type', 'INSERT', \sprintf('NEW.task_type_id = %d', $s['replacement']->getId()), 'NEW'],
            'dissociation' => ['team_task_type', 'DELETE', \sprintf('OLD.task_type_id = %d', $s['old']->getId()), 'OLD'],
            'soft_delete' => ['task_type', 'UPDATE', \sprintf('NEW.id = %d AND NEW.deleted_at IS NOT NULL', $s['old']->getId()), 'NEW'],
        };
        $function = 'kanbai_test_refuse_'.$step.'_'.$this->suffix;
        $this->connection->executeStatement(\sprintf(
            'CREATE FUNCTION %s() RETURNS trigger AS $$ BEGIN IF %s THEN RAISE EXCEPTION \'refused by test\'; END IF; RETURN %s; END $$ LANGUAGE plpgsql',
            $function,
            $condition,
            $returned,
        ));
        $this->connection->executeStatement(\sprintf('CREATE TRIGGER %1$s BEFORE %2$s ON %3$s FOR EACH ROW EXECUTE FUNCTION %1$s()', $function, $event, $table));
        $nestingLevel = $this->connection->getTransactionNestingLevel();

        try {
            $this->deletion->deleteWithReassignment($s['old'], $s['replacement']);
            self::fail('the deletion was expected to fail');
        } catch (\Throwable $e) {
            self::assertStringContainsString('refused by test', $e->getMessage());
        }

        self::assertSame($nestingLevel, $this->connection->getTransactionNestingLevel(), 'the transaction is rolled back');
        // The type keeps every association, with its rules.
        self::assertSame(3, $this->countAssociationsOf($s['old']));
        self::assertSame([$s['old']->getId()], $this->associatedTypeIds($s['associatedOnly']));
        self::assertSame(['required_approvals' => 0, 'story_points_required' => false], $this->rules($s['associatedOnly'], $s['old']));
        self::assertSame([$s['old']->getId()], $this->associatedTypeIds($s['archived']));
        self::assertSame(
            $this->sortedIds($s['old'], $s['replacement']),
            $this->associatedTypeIds($s['alreadyHasReplacement']),
        );
        // The replacement was associated nowhere new.
        self::assertSame([], $this->associatedTypeIds($s['tasksOnly']));
        self::assertSame(1, $this->countAssociationsOf($s['replacement']), 'only the pre-existing association');
        self::assertSame(self::CUSTOM_RULES, $this->rules($s['alreadyHasReplacement'], $s['replacement']));
        // No task reassigned, the type still active.
        foreach ($s['tasks'] as $task) {
            self::assertSame($s['old']->getId(), $this->typeIdOf($task));
        }
        self::assertTrue($this->isActive($s['old']));
    }

    public function testWithoutReplacementTheTypeMustStillBeDissociatedFirst(): void
    {
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Old');
        $this->persistAssociation($team, $type, 1, false);
        [$type] = $this->reload($type);

        try {
            self::getContainer()->get(TaskTypeDeletion::class)->delete($type);
            self::fail('TaskTypeInUseException expected');
        } catch (TaskTypeInUseException) {
        }

        self::assertSame([$type->getId()], $this->associatedTypeIds($team));
        self::assertTrue($this->isActive($type));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Teams: "associatedOnly" (type only, no task), "alreadyHasReplacement" (type and
     * replacement with custom rules, one task), "archived" (archived team, type, archived task),
     * "tasksOnly" (tasks of the type, type not associated), "unrelated" (another type only).
     *
     * @return array{old: TaskType, replacement: TaskType, other: TaskType, associatedOnly: Team, alreadyHasReplacement: Team, archived: Team, tasksOnly: Team, unrelated: Team, concerned: list<Team>, tasks: list<Task>}
     */
    private function scenario(): array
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
        $tasks = [
            $this->persistTask($alreadyHasReplacement, $old, $alice),
            $this->persistTask($archived, $old, $alice, true),
            $this->persistTask($tasksOnly, $old, $alice),
            $this->persistTask($tasksOnly, $old, $alice, true),
        ];
        [$old, $replacement] = $this->reload($old, $replacement);

        return [
            'old' => $old,
            'replacement' => $replacement,
            'other' => $other,
            'associatedOnly' => $associatedOnly,
            'alreadyHasReplacement' => $alreadyHasReplacement,
            'archived' => $archived,
            'tasksOnly' => $tasksOnly,
            'unrelated' => $unrelated,
            'concerned' => [$associatedOnly, $alreadyHasReplacement, $archived, $tasksOnly],
            'tasks' => $tasks,
        ];
    }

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

    private function persistAssociation(Team $team, TaskType $type, int $requiredApprovals, bool $storyPointsRequired): void
    {
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $association->changeStoryPointsRequired($storyPointsRequired);
        $this->entityManager->persist($association);
        $this->entityManager->flush();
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

    private function countAssociationsOf(TaskType $type): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM team_task_type WHERE task_type_id = ?', [$type->getId()]);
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
}
