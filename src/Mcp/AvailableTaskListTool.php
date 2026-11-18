<?php

namespace App\Mcp;

use App\Entity\Developer;
use App\Service\Task\AvailableTaskList;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Lists the tasks an agent can pick up. Acts on behalf of the developer authenticated by the MCP
 * token; changes nothing.
 */
final readonly class AvailableTaskListTool
{
    public function __construct(
        private Security $security,
        private AvailableTaskList $availableTasks,
        private ToolFailures $failures,
    ) {
    }

    /**
     * @return array{tasks: list<\App\Dto\TaskView>}
     */
    #[McpTool(
        name: 'list_available_tasks',
        description: 'Lists the tasks available to work on: To do, unassigned, not blocked, in the active sprint of a team of the authenticated developer (archived or not), in backlog order. Each task has its id, title, project, team, type, story points, status, backlog position, blocked and ready-for-work flags and approval counts. No argument.',
    )]
    #[Schema(additionalProperties: false)]
    public function __invoke(): array
    {
        $developer = $this->security->getUser();
        if (!$developer instanceof Developer) {
            throw new \LogicException('The MCP request is not authenticated as a developer.');
        }

        try {
            return ['tasks' => $this->availableTasks->listFor($developer)];
        } catch (\Throwable $e) {
            throw $this->failures->internal('list_available_tasks', $e, $developer);
        }
    }
}
