<?php

namespace App\Tests\Functional\Mcp;

use App\Domain\Task\TaskStatus;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Sprint\SprintClosing;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 117 through the MCP server. The server exposes no tool editing the title, description,
 * DoD, story points, team, type, attachments or approvals of an existing task (TASK 068,
 * ForbiddenOperationsTest), so the closing lock has no MCP refusal of its own. What the agent can
 * do on a frozen task (Done, taken part in a closed sprint) is checked here:
 * - add_comment stays allowed (comments are not frozen, TASK 030) and changes neither the task nor
 *   the closed sprint;
 * - start_task cannot reopen it (TASK 066: "une tâche déjà clôturée et définitive ne peut pas être
 *   réouverte ou modifiée"): tool error, nothing changed.
 */
final class ClosedTaskLockMcpTest extends WebTestCase
{
    use McpToolCallTrait;

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testAnAgentCanCommentAFrozenTaskWithoutChangingIt(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        [$taskId, $sprintId] = $this->frozenTask($alice);
        $before = $this->snapshot($taskId, $sprintId);

        $comment = $this->callToolSuccessfully($this->tokenOf($alice), 'add_comment', [
            'id' => $taskId,
            'content' => self::textDocument('Post-mortem note'),
        ]);

        self::assertIsInt($comment['id']);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM comment WHERE task_id = ?', [$taskId]));
        self::assertSame($before, $this->snapshot($taskId, $sprintId));
    }

    public function testAnAgentCannotReopenAFrozenTask(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        [$taskId, $sprintId] = $this->frozenTask($alice);
        $before = $this->snapshot($taskId, $sprintId);

        $this->assertRefused($this->callTool($this->tokenOf($alice), 'start_task', ['id' => $taskId]));

        self::assertSame($before, $this->snapshot($taskId, $sprintId));
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(int $taskId, int $sprintId): array
    {
        $connection = $this->connection();

        return [
            'task' => $connection->fetchAssociative('SELECT title, description, dod, story_points, status, project_id, team_id, type_id FROM task WHERE id = ?', [$taskId]),
            'assignees' => $connection->fetchFirstColumn('SELECT developer_id FROM task_assignment WHERE task_id = ? ORDER BY developer_id', [$taskId]),
            'approvals' => $connection->fetchAllAssociative('SELECT developer_id, approved_at FROM approval WHERE task_id = ? ORDER BY developer_id', [$taskId]),
            'sprint' => $connection->fetchAssociative('SELECT * FROM sprint WHERE id = ?', [$sprintId]),
            'occurrences' => $connection->fetchAllAssociative('SELECT * FROM sprint_occurrence WHERE task_id = ? ORDER BY id', [$taskId]),
        ];
    }

    /**
     * A Done task assigned to the developer, in sprint 1 of its team, closed through SprintClosing.
     *
     * @return array{int, int} task ID, sprint ID
     */
    private function frozenTask(\App\Entity\Developer $developer): array
    {
        $em = $this->entityManager();
        $developer = $this->managed($developer);
        $team = new Team('Core '.$this->suffix);
        $type = new TaskType('Feature '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired(false);
        $project = new Project('Project '.$this->suffix);
        $task = new Task('Frozen task', $project, $team, $type, $developer);
        $task->setBacklogPosition(0);
        $task->setStoryPoints(2.0);
        $task->assign($developer);
        $task->moveToStatus(TaskStatus::Done);
        $sprint = new Sprint($team, 1, 'Sprint 1 '.$this->suffix, new \DateTimeImmutable('-10 days'));
        foreach ([$team, $type, $association, $project, $task, $sprint] as $entity) {
            $em->persist($entity);
        }
        $em->persist(SprintOccurrence::planned($sprint, $task, 2.0));
        $em->flush();

        /** @var SprintClosing $closing */
        $closing = static::getContainer()->get('test.'.SprintClosing::class);
        $closing->close((int) $team->getId(), [(int) $task->getId() => ['done' => 2.0, 'remaining' => null]], $developer);
        $em->clear();

        return [(int) $task->getId(), (int) $sprint->getId()];
    }

    private function connection(): \Doctrine\DBAL\Connection
    {
        return $this->entityManager()->getConnection();
    }
}
