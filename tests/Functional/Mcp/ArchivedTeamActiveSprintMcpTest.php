<?php

namespace App\Tests\Functional\Mcp;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 200 (point 1): the active sprint of an archived team (kept alive until it is closed, TASK
 * 184) stays in the MCP scope. Decision (Kanbai.md §15, default rule): list_available_tasks lists
 * the To do, unassigned, unblocked tasks of the active sprints of the teams of the developer,
 * archived teams included; start_task starts them and get_task announces start_task. A single rule
 * is shared by the three tools.
 *
 * Called like a real agent: JSON-RPC "tools/call" on POST /mcp with the personal MCP token.
 */
final class ArchivedTeamActiveSprintMcpTest extends WebTestCase
{
    use McpToolCallTrait;

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testATaskOfTheActiveSprintOfAnArchivedTeamIsListedAnnouncedAndStartable(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);
        $team = $this->newTeam($alice);
        $taskId = $this->taskInActiveSprint($team, $alice);
        $this->archiveTeam($team);

        $listed = $this->callToolSuccessfully($token, 'list_available_tasks', []);
        self::assertSame([$taskId], array_map(static fn (array $task): int => $task['id'], $listed['tasks']));

        $read = $this->callToolSuccessfully($token, 'get_task', ['id' => $taskId]);
        self::assertTrue($read['inActiveSprint']);
        self::assertSame(['start_task'], $read['availableTools']);

        $started = $this->callToolSuccessfully($token, 'start_task', ['id' => $taskId]);
        self::assertSame('in_progress', $started['status']);
        self::assertSame([$alice->getId()], array_map(static fn (array $assignee): int => $assignee['id'], $started['assignees']));

        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Task::class, $taskId);
        self::assertNotNull($stored);
        self::assertSame(TaskStatus::InProgress, $stored->getStatus());
    }

    public function testATaskOfAnArchivedTeamIsNotListedForANonMember(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $team = $this->newTeam($alice);
        $taskId = $this->taskInActiveSprint($team, $alice);
        $this->archiveTeam($team);

        $token = $this->tokenOf($bob);
        self::assertSame([], $this->callToolSuccessfully($token, 'list_available_tasks', [])['tasks']);
        self::assertSame([], $this->callToolSuccessfully($token, 'get_task', ['id' => $taskId])['availableTools']);
    }

    public function testABacklogTaskOfAnArchivedTeamIsNeitherListedNorAnnounced(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);
        $team = $this->newTeam($alice);
        $this->taskInActiveSprint($team, $alice);
        $backlogId = $this->task($team, $alice, null);
        $this->archiveTeam($team);

        $listed = $this->callToolSuccessfully($token, 'list_available_tasks', []);
        self::assertNotContains($backlogId, array_map(static fn (array $task): int => $task['id'], $listed['tasks']));
        self::assertSame([], $this->callToolSuccessfully($token, 'get_task', ['id' => $backlogId])['availableTools']);
    }

    // ------------------------------------------------------------------ fixtures

    private function newTeam(Developer ...$members): Team
    {
        $team = new Team('Archived team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        foreach ($members as $member) {
            $team->addMember($this->managed($member));
        }
        $this->entityManager()->persist($team);
        $this->entityManager()->flush();

        return $team;
    }

    /** A To do, unassigned task planned in a new active sprint of the team (called once per team). */
    private function taskInActiveSprint(Team $team, Developer $creator): int
    {
        $em = $this->entityManager();
        $sprint = new Sprint($this->managedTeam($team), 1, 'Sprint '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $em->persist($sprint);
        $em->flush();

        return $this->task($team, $creator, $sprint);
    }

    private function task(Team $team, Developer $creator, ?Sprint $sprint): int
    {
        $em = $this->entityManager();
        $project = new Project('Archived project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Archived type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $em->persist($project);
        $em->persist($type);
        $em->flush();
        $association = new TeamTaskType($this->managedTeam($team), $type);
        $association->changeStoryPointsRequired(false);
        $em->persist($association);

        $task = new Task('Task of an archived team', $project, $this->managedTeam($team), $type, $this->managed($creator));
        $task->setStoryPoints(3.0);
        $em->persist($task);
        $em->flush();
        if (null !== $sprint) {
            $em->persist(SprintOccurrence::planned($sprint, $task, 3.0));
            $em->flush();
        }

        return (int) $task->getId();
    }

    private function archiveTeam(Team $team): void
    {
        $this->managedTeam($team)->archive();
        $this->entityManager()->flush();
        $this->entityManager()->clear();
    }

    private function managedTeam(Team $team): Team
    {
        $managed = $this->entityManager()->find(Team::class, $team->getId());
        self::assertNotNull($managed);

        return $managed;
    }
}
