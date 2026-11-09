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
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 118 through the MCP server: an archived task is read only, like through the API.
 *
 * The MCP exposes no tool assigning, unassigning or managing task attachments directly (TASK 068,
 * ForbiddenOperationsTest). The tools that change assignees or attachments are start_task
 * (assigns the developer of the token to an unassigned task), finish_task, and add_comment with
 * "files" (stored as attachments). Archived tasks are outside the operational MCP scope
 * (Kanbai.md, section MCP): on an archived task, each of them is refused with the tool error
 * "Task not found." and changes nothing (task row, assignees, approvals, attachments, comments).
 * The same tools keep working on a task that is not archived (non-regression).
 */
final class ArchivedTaskWritesMcpTest extends WebTestCase
{
    use McpToolCallTrait;

    private const string NOT_FOUND = 'Task not found.';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testStartTaskCannotAssignTheAgentToAnArchivedTask(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistTask($alice, TaskStatus::ToDo, archived: true);
        $before = $this->snapshot($taskId);

        $this->assertToolRefused($this->callTool($this->tokenOf($alice), 'start_task', ['id' => $taskId]), self::NOT_FOUND);

        self::assertSame($before, $this->snapshot($taskId));
        self::assertSame([], $before['assignees']);
    }

    public function testFinishTaskCannotChangeAnArchivedTask(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistTask($alice, TaskStatus::InProgress, assignees: [$alice], archived: true);
        $before = $this->snapshot($taskId);

        $this->assertToolRefused($this->callTool($this->tokenOf($alice), 'finish_task', ['id' => $taskId]), self::NOT_FOUND);

        self::assertSame($before, $this->snapshot($taskId));
    }

    public function testAddCommentCannotAddAttachmentsToAnArchivedTask(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistTask($alice, TaskStatus::ToDo, archived: true);
        $before = $this->snapshot($taskId);

        $message = $this->callTool($this->tokenOf($alice), 'add_comment', [
            'id' => $taskId,
            'content' => self::textDocument('Logs attached'),
            'files' => [['name' => 'logs.txt', 'data' => base64_encode('some logs')]],
        ]);

        $this->assertToolRefused($message, self::NOT_FOUND);
        self::assertSame($before, $this->snapshot($taskId));
    }

    public function testTheSameToolsStillWorkOnANonArchivedTask(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistTask($alice, TaskStatus::ToDo);

        $this->callToolSuccessfully($this->tokenOf($alice), 'start_task', ['id' => $taskId]);
        self::assertSame([$alice->getId()], $this->snapshot($taskId)['assignees']);

        $comment = $this->callToolSuccessfully($this->tokenOf($alice), 'add_comment', [
            'id' => $taskId,
            'content' => self::textDocument('Logs attached'),
            'files' => [['name' => 'logs.txt', 'data' => base64_encode('some logs')]],
        ]);
        self::assertCount(1, $comment['attachments']);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM attachment WHERE task_id = ?', [$taskId]));
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(int $taskId): array
    {
        $connection = $this->connection();

        return [
            'task' => $connection->fetchAssociative('SELECT title, description, dod, story_points, status, project_id, team_id, type_id, archived_at, updated_at FROM task WHERE id = ?', [$taskId]),
            'assignees' => array_map(intval(...), $connection->fetchFirstColumn('SELECT developer_id FROM task_assignment WHERE task_id = ? ORDER BY developer_id', [$taskId])),
            'approvals' => $connection->fetchAllAssociative('SELECT developer_id, approved_at FROM approval WHERE task_id = ? ORDER BY developer_id', [$taskId]),
            'attachments' => $connection->fetchAllAssociative('SELECT id, original_name, context FROM attachment WHERE task_id = ? ORDER BY id', [$taskId]),
            'comments' => $connection->fetchFirstColumn('SELECT id FROM comment WHERE task_id = ? ORDER BY id', [$taskId]),
        ];
    }

    /**
     * A task of a team the developer is a member of, planned in the active sprint of that team (so
     * that only the archiving can explain a refusal of start_task), archived when asked.
     *
     * @param list<Developer> $assignees
     */
    private function persistTask(Developer $creator, TaskStatus $status, array $assignees = [], bool $archived = false): int
    {
        $em = $this->entityManager();
        $creator = $this->managed($creator);
        $team = new Team('Core '.$this->suffix);
        $team->addMember($creator);
        $type = new TaskType('Feature '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired(false);
        $project = new Project('Project '.$this->suffix);
        $task = new Task('Archived task', $project, $team, $type, $creator);
        $task->setBacklogPosition(0);
        $task->setStoryPoints(2.0);
        $sprint = new Sprint($team, 1, 'Sprint 1 '.$this->suffix, new \DateTimeImmutable('-2 days'));
        foreach ([$team, $type, $association, $project, $task, $sprint] as $entity) {
            $em->persist($entity);
        }
        $em->persist(SprintOccurrence::planned($sprint, $task, 2.0));
        $em->flush();

        $task->moveToStatus($status);
        foreach ($assignees as $assignee) {
            $task->assign($this->managed($assignee));
        }
        if ($archived) {
            $task->archive($creator, 'Archived for the test');
        }
        $em->flush();

        $id = (int) $task->getId();
        $em->clear();

        return $id;
    }

    private function connection(): Connection
    {
        return $this->entityManager()->getConnection();
    }
}
