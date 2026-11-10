<?php

namespace App\Tests\Integration\TaskTypeGlobalDeletion;

use App\Domain\TaskType\TaskTypeDeletionImpact;
use App\Domain\TaskType\TaskTypeDeletionImpactTeam;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Service\TaskType\TaskTypeGlobalDeletion;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 128: the impact announced before a global deletion matches what the deletion really does.
 *
 * Contract (App\Service\TaskType\TaskTypeGlobalDeletion::impact()):
 * - TaskTypeDeletionImpact::$taskCount: every task using the type (all teams, all statuses,
 *   archived ones included);
 * - TaskTypeDeletionImpact::$teams: list<App\Domain\TaskType\TaskTypeDeletionImpactTeam>, one per
 *   team associated with the type OR having tasks of it (archived teams included), ordered by
 *   team name then id;
 * - TaskTypeDeletionImpactTeam: final readonly value object with public properties
 *   `Team $team`, `bool $associated` (associated with the deleted type) and `int $taskCount`
 *   (tasks of the type in that team, all statuses, archived included).
 *
 * After deleteWithReassignment(): the tasks moved to the replacement in each team are exactly
 * the announced per-team counts, their total is the announced total, and the teams which hold
 * the replacement because of the deletion are among the announced ones.
 */
final class TaskTypeDeletionImpactTotalTest extends KernelTestCase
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

    public function testTheImpactListsEveryConcernedTeamWithItsTaskCount(): void
    {
        $s = $this->scenario();

        $impact = $this->deletion->impact($s['old']);

        self::assertInstanceOf(TaskTypeDeletionImpact::class, $impact);
        self::assertSame(7, $impact->taskCount);
        self::assertContainsOnlyInstancesOf(TaskTypeDeletionImpactTeam::class, $impact->teams);
        self::assertSame([
            [$s['alpha']->getId(), true, 2],
            [$s['bravo']->getId(), false, 3],
            [$s['charlie']->getId(), true, 0],
            [$s['delta']->getId(), false, 1],
            [$s['echo']->getId(), true, 1],
        ], array_map(
            static fn (TaskTypeDeletionImpactTeam $entry): array => [$entry->team->getId(), $entry->associated, $entry->taskCount],
            $impact->teams,
        ));
    }

    public function testTheAnnouncedTotalEqualsTheNumberOfTasksReallyReassigned(): void
    {
        $s = $this->scenario();
        $impact = $this->deletion->impact($s['old']);
        $announcedByTeam = [];
        foreach ($impact->teams as $entry) {
            $announcedByTeam[(int) $entry->team->getId()] = $entry->taskCount;
        }
        $replacementTasksBefore = $this->countTasksByTeam($s['replacement']);
        $replacementTeamsBefore = $this->teamIdsHolding($s['replacement']);

        $this->deletion->deleteWithReassignment($s['old'], $s['replacement']);

        $replacementTasksAfter = $this->countTasksByTeam($s['replacement']);
        $reassignedByTeam = [];
        foreach ($replacementTasksAfter as $teamId => $count) {
            $moved = $count - ($replacementTasksBefore[$teamId] ?? 0);
            if ($moved > 0) {
                $reassignedByTeam[$teamId] = $moved;
            }
        }
        self::assertSame([], $this->countTasksByTeam($s['old']), 'every task of the type was reassigned');
        // Total shown == total really reassigned.
        self::assertSame(array_sum($announcedByTeam), $impact->taskCount);
        self::assertSame($impact->taskCount, array_sum($reassignedByTeam));
        // Per team too (teams without task announced with 0).
        $announcedWithTasks = array_filter($announcedByTeam, static fn (int $count): bool => $count > 0);
        ksort($announcedWithTasks);
        ksort($reassignedByTeam);
        self::assertSame($announcedWithTasks, $reassignedByTeam);
        // Every team which got the replacement through the deletion was announced.
        $newlyHolding = array_values(array_diff($this->teamIdsHolding($s['replacement']), $replacementTeamsBefore));
        self::assertSame([], array_values(array_diff($newlyHolding, array_keys($announcedByTeam))));
        self::assertContains($s['bravo']->getId(), $newlyHolding);
        self::assertContains($s['delta']->getId(), $newlyHolding);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Teams: alpha (associated, 2 tasks), bravo (tasks only: 3, another type associated, plus a
     * task of the replacement before the deletion), charlie (associated, no task), delta
     * (archived, tasks only: 1 archived), echo (archived, associated, 1 archived task), foxtrot
     * (unrelated: other type only).
     *
     * @return array{old: TaskType, replacement: TaskType, alpha: Team, bravo: Team, charlie: Team, delta: Team, echo: Team, foxtrot: Team}
     */
    private function scenario(): array
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $alpha = $this->persistTeam('Alpha');
        $bravo = $this->persistTeam('Bravo');
        $charlie = $this->persistTeam('Charlie');
        $delta = $this->persistTeam('Delta', true);
        $echo = $this->persistTeam('Echo', true);
        $foxtrot = $this->persistTeam('Foxtrot');
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $other = $this->persistType('Other');
        $this->persistAssociation($alpha, $old);
        $this->persistAssociation($bravo, $other);
        $this->persistAssociation($charlie, $old);
        $this->persistAssociation($echo, $old);
        $this->persistAssociation($foxtrot, $other);
        $this->persistTask($alpha, $old, $alice);
        $this->setTaskStatus($this->persistTask($alpha, $old, $alice), 'in_progress');
        $this->persistTask($bravo, $old, $alice);
        $this->setTaskStatus($this->persistTask($bravo, $old, $alice), 'done');
        $this->setTaskStatus($this->persistTask($bravo, $old, $alice, true), 'done');
        $this->persistTask($bravo, $other, $alice);
        $this->persistTask($bravo, $replacement, $alice);
        $this->persistTask($delta, $old, $alice, true);
        $this->persistTask($echo, $old, $alice, true);
        $this->persistTask($foxtrot, $other, $alice);
        [$old, $replacement] = $this->reload($old, $replacement);

        return [
            'old' => $old,
            'replacement' => $replacement,
            'alpha' => $alpha,
            'bravo' => $bravo,
            'charlie' => $charlie,
            'delta' => $delta,
            'echo' => $echo,
            'foxtrot' => $foxtrot,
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

    private function persistAssociation(Team $team, TaskType $type): void
    {
        $this->entityManager->persist(new TeamTaskType($team, $type));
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

    /**
     * @return array<int, int> number of tasks of the type, by team id (ascending)
     */
    private function countTasksByTeam(TaskType $type): array
    {
        $counts = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT team_id, COUNT(*) AS n FROM task WHERE type_id = ? GROUP BY team_id ORDER BY team_id',
            [$type->getId()],
        ) as $row) {
            $counts[(int) $row['team_id']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * @return list<int> ascending
     */
    private function teamIdsHolding(TaskType $type): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT team_id FROM team_task_type WHERE task_type_id = ? ORDER BY team_id',
            [$type->getId()],
        ));
    }
}
