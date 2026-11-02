<?php

namespace App\Tests\Integration\TeamTaskTypeRules;

use App\Domain\TaskType\Exception\InvalidRequiredApprovalsException;
use App\Domain\TaskType\Exception\TaskTypeNotAssociatedException;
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
use App\Service\TaskType\TeamTaskTypeRules;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 023: editing the rules of a type/team association (App\Service\TaskType\TeamTaskTypeRules).
 *
 * Contract:
 * - update(Team $team, TaskType $taskType, ?int $requiredApprovals, ?bool $storyPointsRequired): TeamTaskType
 *   -- partial update of the association's rules (null = unchanged), flushed; returns the
 *   association. Any developer may do it (no actor, no membership check); archived teams
 *   included (editing rules is not new work).
 *   Throws (all \DomainException, nothing changed):
 *   - App\Domain\TaskType\Exception\TaskTypeNotAssociatedException when $taskType is not
 *     associated with $team;
 *   - App\Domain\TaskType\Exception\InvalidRequiredApprovalsException when $requiredApprovals
 *     is negative (the other rule is not changed either).
 * - Effects: the new rules apply immediately to existing tasks (Ready for work is computed on
 *   the fly by App\Service\Task\ReadyForWork); existing approvals are kept; the rules of other
 *   (team, type) pairs are unchanged; making story points mandatory does not remove tasks
 *   without story points from an active sprint.
 *
 * Fetched with static::getContainer()->get(...): both services must stay available in the
 * test container (used by a controller/service, or a public `test.` alias).
 */
final class TeamTaskTypeRulesTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private TeamTaskTypeRules $rules;
    private ReadyForWork $readyForWork;
    private string $suffix;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->rules = self::getContainer()->get(TeamTaskTypeRules::class);
        $this->readyForWork = self::getContainer()->get(ReadyForWork::class);
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ---------------------------------------------------------------- update

    public function testUpdateChangesBothRules(): void
    {
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2, true);

        $association = $this->rules->update($team, $type, 0, false);

        self::assertSame($team, $association->getTeam());
        self::assertSame($type, $association->getTaskType());
        self::assertSame(0, $association->getRequiredApprovals());
        self::assertFalse($association->areStoryPointsRequired());
        self::assertSame(['required_approvals' => 0, 'story_points_required' => false], $this->storedRules($team, $type));
    }

    public function testUpdateOnlyChangesTheRequiredApprovalsWhenStoryPointsAreNotGiven(): void
    {
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2, false);

        $association = $this->rules->update($team, $type, 5, null);

        self::assertSame(5, $association->getRequiredApprovals());
        self::assertFalse($association->areStoryPointsRequired());
        self::assertSame(['required_approvals' => 5, 'story_points_required' => false], $this->storedRules($team, $type));
    }

    public function testUpdateOnlyChangesTheStoryPointsRuleWhenApprovalsAreNotGiven(): void
    {
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 3, false);

        $association = $this->rules->update($team, $type, null, true);

        self::assertSame(3, $association->getRequiredApprovals());
        self::assertTrue($association->areStoryPointsRequired());
        self::assertSame(['required_approvals' => 3, 'story_points_required' => true], $this->storedRules($team, $type));
    }

    public function testUpdateWorksOnReloadedEntities(): void
    {
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2, true);
        $this->entityManager->clear();
        $team = $this->entityManager->find(Team::class, $team->getId());
        $type = $this->entityManager->find(TaskType::class, $type->getId());
        self::assertNotNull($team);
        self::assertNotNull($type);

        $this->rules->update($team, $type, 1, false);

        self::assertSame(['required_approvals' => 1, 'story_points_required' => false], $this->storedRules($team, $type));
    }

    public function testRulesOfAnArchivedTeamCanBeChanged(): void
    {
        $team = $this->persistArchivedTeam('Legacy');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2, true);

        $this->rules->update($team, $type, 1, false);

        self::assertSame(['required_approvals' => 1, 'story_points_required' => false], $this->storedRules($team, $type));
    }

    public function testRulesOfOtherPairsAreUnchanged(): void
    {
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $otherType = $this->persistType('Bug');
        $this->persistAssociation($core, $type, 2, true);
        $this->persistAssociation($core, $otherType, 2, true);
        $this->persistAssociation($platform, $type, 2, true);

        $this->rules->update($core, $type, 0, false);

        self::assertSame(['required_approvals' => 0, 'story_points_required' => false], $this->storedRules($core, $type));
        self::assertSame(['required_approvals' => 2, 'story_points_required' => true], $this->storedRules($core, $otherType));
        self::assertSame(['required_approvals' => 2, 'story_points_required' => true], $this->storedRules($platform, $type));
    }

    public function testUpdatingANonAssociatedPairIsRefused(): void
    {
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($platform, $type, 2, true);

        try {
            $this->rules->update($core, $type, 0, false);
            self::fail('TaskTypeNotAssociatedException expected');
        } catch (TaskTypeNotAssociatedException $e) {
            self::assertInstanceOf(\DomainException::class, $e);
        }

        self::assertSame(0, $this->countAssociationRows($core, $type));
        self::assertSame(['required_approvals' => 2, 'story_points_required' => true], $this->storedRules($platform, $type));
    }

    public function testANegativeNumberOfRequiredApprovalsIsRefusedAndNothingChanges(): void
    {
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2, true);

        try {
            $this->rules->update($team, $type, -1, false);
            self::fail('InvalidRequiredApprovalsException expected');
        } catch (InvalidRequiredApprovalsException $e) {
            self::assertInstanceOf(\DomainException::class, $e);
        }

        $this->entityManager->clear();
        self::assertSame(['required_approvals' => 2, 'story_points_required' => true], $this->storedRules($team, $type));
    }

    // ---------------------------------------------------------------- effects

    public function testLoweringTheRequiredApprovalsMakesATaskReadyForWorkImmediately(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2, true);
        $task = $this->persistTask($team, $type, $alice);
        $task->approve($bob);
        $this->entityManager->flush();
        self::assertFalse($this->readyForWork->isReady($task));

        $this->rules->update($team, $type, 1, null);

        self::assertTrue($this->readyForWork->isReady($task));
        self::assertTrue($this->readyForWork->isReady($this->reloadTask($task)));
    }

    public function testLoweringTheRequiredApprovalsToZeroMakesATaskWithoutApprovalReady(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2, true);
        $task = $this->persistTask($team, $type, $alice);
        self::assertFalse($this->readyForWork->isReady($task));

        $this->rules->update($team, $type, 0, null);

        self::assertTrue($this->readyForWork->isReady($this->reloadTask($task)));
    }

    public function testRaisingTheRequiredApprovalsRemovesReadyForWorkAndKeepsTheApprovals(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2, true);
        $task = $this->persistTask($team, $type, $alice);
        $task->approve($bob);
        $task->approve($carol);
        $this->entityManager->flush();
        self::assertTrue($this->readyForWork->isReady($task));

        $this->rules->update($team, $type, 3, null);

        self::assertFalse($this->readyForWork->isReady($task));
        $reloaded = $this->reloadTask($task);
        self::assertFalse($this->readyForWork->isReady($reloaded));
        self::assertSame(2, $reloaded->countApprovals());
        self::assertSame(2, $this->countApprovalRows($task));
    }

    public function testLoweringTheRequiredApprovalsDoesNotMakeABlockedTaskReady(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2, true);
        $task = $this->persistTask($team, $type, $alice);
        $task->block($alice, 'Waiting for the API contract');
        $this->entityManager->flush();

        $this->rules->update($team, $type, 0, null);

        self::assertFalse($this->readyForWork->isReady($this->reloadTask($task)));
    }

    public function testChangingTheRulesOfOneTeamDoesNotAffectTasksOfAnotherTeam(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($core, $type, 2, true);
        $this->persistAssociation($platform, $type, 2, true);
        $platformTask = $this->persistTask($platform, $type, $alice);

        $this->rules->update($core, $type, 0, null);

        self::assertFalse($this->readyForWork->isReady($this->reloadTask($platformTask)));
    }

    public function testMakingStoryPointsMandatoryKeepsTasksWithoutStoryPointsInTheActiveSprint(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2, false);
        $task = $this->persistTask($team, $type, $alice);
        self::assertNull($task->getStoryPoints());
        $sprint = new Sprint($team, 1, 'Sprint 1 - Core '.$this->suffix);
        $this->entityManager->persist($sprint);
        $this->entityManager->persist(SprintOccurrence::planned($sprint, $task, null));
        $this->entityManager->flush();

        $this->rules->update($team, $type, null, true);

        self::assertSame(['required_approvals' => 2, 'story_points_required' => true], $this->storedRules($team, $type));
        self::assertSame(1, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sprint_occurrence WHERE sprint_id = ? AND task_id = ?',
            [$sprint->getId(), $task->getId()],
        ));
        self::assertSame(1, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sprint WHERE id = ? AND ended_at IS NULL',
            [$sprint->getId()],
        ));
        self::assertNull($this->connection->fetchOne('SELECT story_points FROM task WHERE id = ?', [$task->getId()]));
    }

    // ---------------------------------------------------------------- helpers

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

    private function persistAssociation(Team $team, TaskType $type, int $requiredApprovals, bool $storyPointsRequired): TeamTaskType
    {
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $association->changeStoryPointsRequired($storyPointsRequired);
        $this->entityManager->persist($association);
        $this->entityManager->flush();

        return $association;
    }

    private function persistTask(Team $team, TaskType $type, Developer $creator): Task
    {
        $project = new Project('Project '.bin2hex(random_bytes(6)));
        $task = new Task('A task', $project, $team, $type, $creator);
        $this->entityManager->persist($project);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return $task;
    }

    private function reloadTask(Task $task): Task
    {
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Task::class, $task->getId());
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    /**
     * @return array{required_approvals: int, story_points_required: bool}
     */
    private function storedRules(Team $team, TaskType $type): array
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

    private function countApprovalRows(Task $task): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM approval WHERE task_id = ?', [$task->getId()]);
    }
}
