<?php

namespace App\Tests\Integration\TeamMembership;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Repository\TeamRepository;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Team\TeamMembership;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 019: team membership use cases (App\Service\Team\TeamMembership).
 *
 * Contract:
 * - add(Team $team, Developer $developer): void -- makes the developer a member and
 *   flushes; idempotent (no duplicate row). Works whatever other teams the developer
 *   belongs to (a developer can belong to several teams).
 * - remove(Team $team, Developer $developer): void -- removes the membership and flushes;
 *   no-op when the developer is not a member. Other memberships are kept, and no task,
 *   assignment, approval, blockage, sprint or sprint occurrence is changed.
 *
 * Fetched with static::getContainer()->get(TeamMembership::class): it must stay available
 * in the test container (used by a controller, or a public `test.` alias under `when@test`).
 */
final class TeamMembershipTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private TeamMembership $membership;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->membership = self::getContainer()->get(TeamMembership::class);
    }

    public function testAddPersistsTheMembership(): void
    {
        $team = $this->persistTeam('Core');
        $alice = $this->register('alice@example.com', 'Alice');

        $this->membership->add($team, $alice);

        self::assertSame([$alice->getId()], $this->memberIds($team));
        self::assertTrue($this->reload($team)->hasMember($this->entityManager->find(Developer::class, $alice->getId())));
    }

    public function testAddIsIdempotent(): void
    {
        $team = $this->persistTeam('Core');
        $alice = $this->register('alice@example.com', 'Alice');
        $this->membership->add($team, $alice);

        $this->membership->add($team, $alice);

        self::assertSame([$alice->getId()], $this->memberIds($team));
    }

    public function testAddingAMemberAgainAfterReloadingDoesNotDuplicateIt(): void
    {
        $team = $this->persistTeam('Core');
        $alice = $this->register('alice@example.com', 'Alice');
        $this->membership->add($team, $alice);
        $this->entityManager->clear();
        $team = $this->entityManager->find(Team::class, $team->getId());
        $alice = $this->entityManager->find(Developer::class, $alice->getId());
        self::assertNotNull($team);
        self::assertNotNull($alice);

        $this->membership->add($team, $alice);

        self::assertSame([$alice->getId()], $this->memberIds($team));
    }

    public function testADeveloperCanBelongToSeveralTeams(): void
    {
        $platform = $this->persistTeam('Platform');
        $core = $this->persistTeam('Core');
        $this->persistTeam('Mobile');
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');

        $this->membership->add($platform, $alice);
        $this->membership->add($core, $alice);
        $this->membership->add($core, $bob);

        self::assertSame([$alice->getId()], $this->memberIds($platform));
        self::assertSame([$alice->getId(), $bob->getId()], $this->memberIds($core));

        $this->entityManager->clear();
        /** @var TeamRepository $teams */
        $teams = $this->entityManager->getRepository(Team::class);
        $reloadedAlice = $this->entityManager->find(Developer::class, $alice->getId());
        self::assertNotNull($reloadedAlice);
        self::assertSame(
            [$core->getId(), $platform->getId()],
            array_map(static fn (Team $team): ?int => $team->getId(), $teams->findByMember($reloadedAlice)),
        );
    }

    public function testRemoveDeletesOnlyThatMembership(): void
    {
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $this->membership->add($core, $alice);
        $this->membership->add($core, $bob);
        $this->membership->add($platform, $alice);

        $this->membership->remove($core, $alice);

        self::assertSame([$bob->getId()], $this->memberIds($core));
        self::assertSame([$alice->getId()], $this->memberIds($platform));
        self::assertFalse($this->reload($core)->hasMember($this->entityManager->find(Developer::class, $alice->getId())));
    }

    public function testRemoveWorksOnReloadedEntities(): void
    {
        $team = $this->persistTeam('Core');
        $alice = $this->register('alice@example.com', 'Alice');
        $this->membership->add($team, $alice);
        $this->entityManager->clear();
        $team = $this->entityManager->find(Team::class, $team->getId());
        $alice = $this->entityManager->find(Developer::class, $alice->getId());
        self::assertNotNull($team);
        self::assertNotNull($alice);

        $this->membership->remove($team, $alice);

        self::assertSame([], $this->memberIds($team));
    }

    public function testRemovingANonMemberIsANoOp(): void
    {
        $team = $this->persistTeam('Core');
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $this->membership->add($team, $bob);

        $this->membership->remove($team, $alice);

        self::assertSame([$bob->getId()], $this->memberIds($team));
    }

    public function testRemovingAMemberChangesNoTaskAssignmentApprovalBlockageNorSprintHistory(): void
    {
        $team = $this->persistTeam('Core');
        $alice = $this->register('alice@example.com', 'Alice');
        $creator = $this->register('carol@example.com', 'Carol');
        $this->membership->add($team, $alice);
        $task = $this->persistTaskWithHistory($team, $alice, $creator);
        $before = $this->snapshot($task->getId(), $team->getId());

        $this->membership->remove($team, $alice);

        self::assertSame([], $this->memberIds($team));
        self::assertSame($before, $this->snapshot($task->getId(), $team->getId()));
        self::assertTrue($this->connection->fetchOne('SELECT active FROM developer WHERE id = ?', [$alice->getId()]));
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

    /**
     * A task of the team assigned to, approved by and blocked by $member, which took part
     * in a closed sprint of the team.
     */
    private function persistTaskWithHistory(Team $team, Developer $member, Developer $creator): Task
    {
        $project = new Project('Kanbai');
        $type = new TaskType('Membership type');
        $task = new Task('A task', $project, $team, $type, $creator);
        $task->setStoryPoints(3.0);
        foreach ([$project, $type, $task] as $entity) {
            $this->entityManager->persist($entity);
        }
        $task->assign($member);
        $task->approve($member);
        $this->entityManager->flush();
        $task->block($member, 'Waiting for the API');
        $this->entityManager->flush();

        $sprint = new Sprint($team, 1, 'Sprint 1');
        $occurrence = SprintOccurrence::planned($sprint, $task, 3.0);
        $this->entityManager->persist($sprint);
        $this->entityManager->persist($occurrence);
        $this->entityManager->flush();
        $occurrence->recordClosing(TaskStatus::InProgress, 1.0, 2.0, 'Half done');
        $sprint->close();
        $this->entityManager->flush();

        return $task;
    }

    /**
     * Raw rows of everything that must survive a membership change.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshot(?int $taskId, ?int $teamId): array
    {
        $snapshot = [];
        $snapshot['task'] = $this->connection->fetchAllAssociative('SELECT * FROM task WHERE id = ?', [$taskId]);
        foreach (['task_assignment', 'approval', 'blockage', 'sprint_occurrence'] as $table) {
            $snapshot[$table] = $this->connection->fetchAllAssociative(\sprintf('SELECT * FROM %s WHERE task_id = ? ORDER BY id', $table), [$taskId]);
        }
        $snapshot['sprint'] = $this->connection->fetchAllAssociative('SELECT * FROM sprint WHERE team_id = ? ORDER BY id', [$teamId]);

        foreach ($snapshot as $table => $rows) {
            self::assertCount(1, $rows, $table);
        }

        return $snapshot;
    }

    /**
     * Member ids read from the database, in id order.
     *
     * @return list<int>
     */
    private function memberIds(Team $team): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT developer_id FROM team_member WHERE team_id = ? ORDER BY developer_id',
            [$team->getId()],
        ));
    }

    private function reload(Team $team): Team
    {
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Team::class, $team->getId());
        self::assertNotNull($reloaded);

        return $reloaded;
    }
}
