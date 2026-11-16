<?php

namespace App\Mcp;

use App\Entity\Developer;
use App\Service\Task\TaskRetrieval;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Returns one task by its ID, with all its data and the full information of its project, in the
 * MCP view of TaskRetrieval (no interface actions, inActiveSprint, availableTools, attachments
 * without URL). Acts on behalf of the developer authenticated by the MCP token.
 */
final readonly class TaskRetrievalTool
{
    public function __construct(
        private Security $security,
        private TaskRetrieval $retrieval,
        private ToolFailures $failures,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'get_task',
        description: 'Returns a task by its ID: all its data (description, DoD, status, team, type, story points, creator, assignees, approvals, comments, blockage history, attachments) and the full information of its project (id, name, url, archived). Also tells whether the task is in an active sprint (inActiveSprint) and which of start_task and finish_task would succeed for you now (availableTools). Attachments (of the task and of its comments) have no URL: pass their id to get_attachment to read them. Archived or unknown tasks are not found.',
    )]
    #[Schema(additionalProperties: false)]
    public function __invoke(int $id): array
    {
        $developer = $this->security->getUser();
        if (!$developer instanceof Developer) {
            throw new \LogicException('The MCP request is not authenticated as a developer.');
        }

        try {
            return $this->retrieval->retrieve($id, $developer) ?? throw new ToolCallException('Task not found.');
        } catch (ToolCallException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw $this->failures->internal('get_task', $e, $developer);
        }
    }
}
