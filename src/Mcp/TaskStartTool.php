<?php

namespace App\Mcp;

use App\Domain\Developer\Exception\InactiveDeveloperException;
use App\Domain\Task\Exception\BlockedTaskStatusChangeException;
use App\Domain\Task\Exception\InvalidStatusTransitionException;
use App\Domain\Task\Exception\InvalidTaskTeamException;
use App\Domain\Task\Exception\ReopeningOutsideActiveSprintException;
use App\Domain\Task\Exception\StatusTransitionOutsideActiveSprintException;
use App\Domain\Task\Exception\TaskStartRefusedException;
use App\Dto\TaskView;
use App\Entity\Developer;
use App\Service\Task\McpTaskStart;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Moves a To do task to In progress. Acts on behalf of the developer authenticated by the MCP
 * token, who becomes the assignee of an unassigned task.
 */
final readonly class TaskStartTool
{
    public function __construct(
        private Security $security,
        private McpTaskStart $start,
        private ToolFailures $failures,
    ) {
    }

    #[McpTool(
        name: 'start_task',
        description: 'Moves a To do task to In progress and returns it with its updated status and assignees. The task must be unassigned (you become its assignee) or already assigned to you; a task assigned only to other developers, a blocked task, a task that is not in an active sprint, a task that is not To do, or a task of a team you are not a member of is refused. Archived or unknown tasks are not found.',
    )]
    #[Schema(additionalProperties: false)]
    public function __invoke(int $id): TaskView
    {
        $developer = $this->security->getUser();
        if (!$developer instanceof Developer) {
            throw new \LogicException('The MCP request is not authenticated as a developer.');
        }

        try {
            return $this->start->start($id, $developer) ?? throw new ToolCallException('Task not found.');
        } catch (ToolCallException $e) {
            throw $e;
        } catch (TaskStartRefusedException|BlockedTaskStatusChangeException|InvalidStatusTransitionException|ReopeningOutsideActiveSprintException|StatusTransitionOutsideActiveSprintException|InactiveDeveloperException|InvalidTaskTeamException $e) {
            throw new ToolCallException($e->getMessage(), 0, $e);
        } catch (\Throwable $e) {
            throw $this->failures->internal('start_task', $e, $developer);
        }
    }
}
