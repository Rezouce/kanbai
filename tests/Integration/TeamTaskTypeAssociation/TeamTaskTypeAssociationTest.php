<?php

namespace App\Tests\Integration\TeamTaskTypeAssociation;

use App\Domain\TaskType\Exception\ArchivedTeamException;
use App\Domain\TaskType\Exception\NotTeamMemberException;
use App\Domain\TaskType\Exception\TaskTypeNotAssociatedException;
use App\Domain\TaskType\Exception\TaskTypeStillUsedByTeamTasksException;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Repository\TeamTaskTypeRepository;
use App\Service\Developer\DeveloperRegistration;
use App\Service\TaskType\TeamTaskTypeAssociation;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 022: type/team association use cases (App\Service\TaskType\TeamTaskTypeAssociation).
 *
 * Contract:
 * - associate(Team $team, TaskType $taskType, Developer $actor): TeamTaskType -- creates and
 *   flushes the association with its own rules (defaults: 2 approvals, story points required).
 *   Idempotent: when it already exists, returns the existing association, rules unchanged,
 *   no duplicate row.
 *   Throws (all \DomainException, nothing persisted):
 *   - App\Domain\TaskType\Exception\NotTeamMemberException when $actor is not a member of $team;
 *   - App\Domain\TaskType\Exception\ArchivedTeamException when $team is archived;
 *   - a \DomainException when $taskType is soft-deleted (class left to the implementation).
 * - dissociate(Team $team, TaskType $taskType, Developer $actor): void -- removes the
 *   association and flushes. The type itself and the associations of other teams (and
 *   their rules) are kept.
 *   Throws (nothing removed):
 *   - NotTeamMemberException when $actor is not a member of $team (checked first);
 *   - App\Domain\TaskType\Exception\TaskTypeNotAssociatedException when $taskType is not
 *     associated with $team (TASK 134, no longer a no-op);
 *   - App\Domain\TaskType\Exception\TaskTypeStillUsedByTeamTasksException when tasks of $team
 *     (archived ones included) use the type -- reassignment comes with TASK 024.
 *
 * Fetched with static::getContainer()->get(TeamTaskTypeAssociation::class): it must stay
 * available in the test container (used by a controller, or a public `test.` alias).
 */
final class TeamTaskTypeAssociationTest extends KernelTestCase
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

    // ---------------------------------------------------------------- associate

    public function testAssociateCreatesAnAssociationWithDefaultRules(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core', $alice);
        $type = $this->persistType('Feature');

        $association = $this->association->associate($team, $type, $alice);

        self::assertNotNull($association->getId());
        self::assertSame($team, $association->getTeam());
        self::assertSame($type, $association->getTaskType());
        self::assertSame(2, $association->getRequiredApprovals());
        self::assertTrue($association->areStoryPointsRequired());
        self::assertSame(['required_approvals' => 2, 'story_points_required' => true], $this->rules($team, $type));

        $this->entityManager->clear();
        $team = $this->entityManager->find(Team::class, $team->getId());
        $type = $this->entityManager->find(TaskType::class, $type->getId());
        self::assertNotNull($team);
        self::assertNotNull($type);
        self::assertTrue($this->repository()->isAssociated($team, $type));
        self::assertSame([$type->getId()], array_map(static fn (TaskType $t): ?int => $t->getId(), $this->repository()->findTypesForTeam($team)));
    }

    public function testAssociateIsIdempotentAndKeepsTheExistingRules(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core', $alice);
        $type = $this->persistType('Feature');
        $existing = $this->association->associate($team, $type, $alice);
        $existing->changeRequiredApprovals(0);
        $existing->changeStoryPointsRequired(false);
        $this->entityManager->flush();
        $this->entityManager->clear();
        $team = $this->entityManager->find(Team::class, $team->getId());
        $type = $this->entityManager->find(TaskType::class, $type->getId());
        $alice = $this->entityManager->find(Developer::class, $alice->getId());
        self::assertNotNull($team);
        self::assertNotNull($type);
        self::assertNotNull($alice);

        $again = $this->association->associate($team, $type, $alice);

        self::assertSame($existing->getId(), $again->getId());
        self::assertSame(0, $again->getRequiredApprovals());
        self::assertFalse($again->areStoryPointsRequired());
        self::assertSame(1, $this->countAssociationRows($team, $type));
        self::assertSame(['required_approvals' => 0, 'story_points_required' => false], $this->rules($team, $type));
    }

    public function testEachTeamAssociationHasItsOwnRules(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core', $alice);
        $platform = $this->persistTeam('Platform', $alice);
        $type = $this->persistType('Feature');

        $coreAssociation = $this->association->associate($core, $type, $alice);
        $platformAssociation = $this->association->associate($platform, $type, $alice);

        self::assertNotSame($coreAssociation->getId(), $platformAssociation->getId());
        $coreAssociation->changeRequiredApprovals(5);
        $coreAssociation->changeStoryPointsRequired(false);
        $this->entityManager->flush();

        self::assertSame(['required_approvals' => 5, 'story_points_required' => false], $this->rules($core, $type));
        self::assertSame(['required_approvals' => 2, 'story_points_required' => true], $this->rules($platform, $type));
        self::assertSame(
            [$core->getId(), $platform->getId()],
            array_map(static fn (Team $t): ?int => $t->getId(), $this->repository()->findTeamsForType($type)),
        );
    }

    public function testANonMemberCannotAssociate(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $alice);
        $this->persistTeam('Platform', $dave);
        $type = $this->persistType('Feature');

        try {
            $this->association->associate($team, $type, $dave);
            self::fail('NotTeamMemberException expected');
        } catch (NotTeamMemberException $e) {
            self::assertInstanceOf(\DomainException::class, $e);
        }

        self::assertSame(0, $this->countAssociationRows($team, $type));
    }

    public function testAssociatingToAnArchivedTeamIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistArchivedTeam('Legacy', $alice);
        $type = $this->persistType('Feature');

        try {
            $this->association->associate($team, $type, $alice);
            self::fail('ArchivedTeamException expected');
        } catch (ArchivedTeamException $e) {
            self::assertInstanceOf(\DomainException::class, $e);
        }

        self::assertSame(0, $this->countAssociationRows($team, $type));
    }

    public function testAssociatingASoftDeletedTypeIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core', $alice);
        $type = $this->persistType('Gone');
        $type->markAsDeleted();
        $this->entityManager->flush();

        try {
            $this->association->associate($team, $type, $alice);
            self::fail('\DomainException expected');
        } catch (\DomainException) {
        }

        self::assertSame(0, $this->countAssociationRows($team, $type));
    }

    // ---------------------------------------------------------------- dissociate

    public function testDissociateRemovesOnlyThatAssociation(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core', $alice);
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $kept = $this->persistType('Kept');
        $this->persistAssociation($core, $type);
        $this->persistAssociation($core, $kept);
        $this->persistAssociation($platform, $type, 3, false);
        $this->persistTask($platform, $type, $alice);

        $this->association->dissociate($core, $type, $alice);

        self::assertSame(0, $this->countAssociationRows($core, $type));
        self::assertSame(1, $this->countAssociationRows($core, $kept));
        self::assertSame(['required_approvals' => 3, 'story_points_required' => false], $this->rules($platform, $type));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM task_type WHERE id = ? AND deleted_at IS NULL', [$type->getId()]));
    }

    public function testDissociateWorksOnReloadedEntities(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core', $alice);
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type);
        $this->entityManager->clear();
        $team = $this->entityManager->find(Team::class, $team->getId());
        $type = $this->entityManager->find(TaskType::class, $type->getId());
        $alice = $this->entityManager->find(Developer::class, $alice->getId());
        self::assertNotNull($team);
        self::assertNotNull($type);
        self::assertNotNull($alice);

        $this->association->dissociate($team, $type, $alice);

        self::assertSame(0, $this->countAssociationRows($team, $type));
        self::assertFalse($this->repository()->isAssociated($team, $type));
    }

    public function testDissociatingANonAssociatedTypeIsRefusedAndChangesNothing(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core', $alice);
        $type = $this->persistType('Feature');
        $kept = $this->persistType('Kept');
        $this->persistAssociation($team, $kept);

        try {
            $this->association->dissociate($team, $type, $alice);
            self::fail('TaskTypeNotAssociatedException expected');
        } catch (TaskTypeNotAssociatedException $e) {
            self::assertInstanceOf(\DomainException::class, $e);
            self::assertStringContainsString($type->getName(), $e->getMessage());
        }

        self::assertSame(0, $this->countAssociationRows($team, $type));
        self::assertSame(1, $this->countAssociationRows($team, $kept));
    }

    public function testANonMemberCannotDissociate(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $alice);
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type);

        try {
            $this->association->dissociate($team, $type, $dave);
            self::fail('NotTeamMemberException expected');
        } catch (NotTeamMemberException $e) {
            self::assertInstanceOf(\DomainException::class, $e);
        }

        self::assertSame(1, $this->countAssociationRows($team, $type));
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
    public function testDissociationIsRefusedWhileTasksOfTheTeamUseTheType(bool $archived): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core', $alice);
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 1, false);
        $this->persistTask($team, $type, $alice, $archived);

        try {
            $this->association->dissociate($team, $type, $alice);
            self::fail('TaskTypeStillUsedByTeamTasksException expected');
        } catch (TaskTypeStillUsedByTeamTasksException $e) {
            self::assertInstanceOf(\DomainException::class, $e);
        }

        self::assertSame(['required_approvals' => 1, 'story_points_required' => false], $this->rules($team, $type));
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

    private function persistArchivedTeam(string $name, Developer ...$members): Team
    {
        $team = $this->persistTeam($name, ...$members);
        $sprint = new Sprint($team, 1, 'Sprint 1 - '.$name);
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

    private function countAssociationRows(Team $team, TaskType $type): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM team_task_type WHERE team_id = ? AND task_type_id = ?',
            [$team->getId(), $type->getId()],
        );
    }

    private function repository(): TeamTaskTypeRepository
    {
        return self::getContainer()->get(TeamTaskTypeRepository::class);
    }
}
