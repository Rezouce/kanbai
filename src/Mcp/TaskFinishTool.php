<?php

namespace App\Mcp;

use App\Domain\Developer\Exception\InactiveDeveloperException;
use App\Domain\Task\Exception\BlockedTaskStatusChangeException;
use App\Domain\Task\Exception\InvalidStatusTransitionException;
use App\Domain\Task\Exception\ReopeningOutsideActiveSprintException;
use App\Domain\Task\Exception\StatusTransitionOutsideActiveSprintException;
use App\Domain\Task\Exception\TaskFinishRefusedException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Dto\TaskView;
use App\Entity\Developer;
use App\Service\Task\McpTaskFinish;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Moves an In progress task to Done, on behalf of the developer authenticated by the MCP token,
 * who must be one of its assignees.
 */
final readonly class TaskFinishTool
{
    public function __construct(
        private Security $security,
        private McpTaskFinish $finish,
        private ToolFailures $failures,
    ) {
    }

    #[McpTool(
        name: 'finish_task',
        description: 'Moves an In progress task to Done and returns it with its updated status and assignees. You must be one of the assignees of the task; an unassigned task, a task assigned only to other developers, a blocked task, a task that is not in an active sprint, or a task that is not In progress is refused. Archived or unknown tasks are not found.',
    )]
    #[Schema(additionalProperties: false)]
    public function __invoke(int $id): TaskView
    {
        $developer = $this->security->getUser();
        if (!$developer instanceof Developer) {
            throw new \LogicException('The MCP request is not authenticated as a developer.');
        }

        try {
            return $this->finish->finish($id, $developer) ?? throw new ToolCallException('Task not found.');
        } catch (ToolCallException $e) {
            throw $e;
        } catch (TaskNotFoundException $e) {
            // Deleted since it was read.
            throw new ToolCallException('Task not found.', 0, $e);
        } catch (TaskFinishRefusedException|BlockedTaskStatusChangeException|InvalidStatusTransitionException|ReopeningOutsideActiveSprintException|StatusTransitionOutsideActiveSprintException|InactiveDeveloperException $e) {
            throw new ToolCallException($e->getMessage(), 0, $e);
        } catch (\Throwable $e) {
            throw $this->failures->internal('finish_task', $e, $developer);
        }
    }
}
