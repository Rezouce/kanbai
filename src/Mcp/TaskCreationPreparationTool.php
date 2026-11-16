<?php

namespace App\Mcp;

use App\Dto\TaskCreationPreparationView;
use App\Entity\Developer;
use App\Service\Task\TaskCreationPreparation;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Returns, in one call, what an agent needs to prepare a task creation. Acts on behalf of the
 * developer authenticated by the MCP token.
 */
final readonly class TaskCreationPreparationTool
{
    public function __construct(
        private Security $security,
        private TaskCreationPreparation $preparation,
        private ToolFailures $failures,
    ) {
    }

    #[McpTool(
        name: 'prepare_task_creation',
        description: 'Returns the active projects (id, name) and the active teams of the authenticated developer, each with its associated task types (id, name): everything needed to create a task. No argument.',
    )]
    #[Schema(additionalProperties: false)]
    public function __invoke(): TaskCreationPreparationView
    {
        $developer = $this->security->getUser();
        if (!$developer instanceof Developer) {
            throw new \LogicException('The MCP request is not authenticated as a developer.');
        }

        try {
            return $this->preparation->prepare($developer);
        } catch (\Throwable $e) {
            throw $this->failures->internal('prepare_task_creation', $e, $developer);
        }
    }
}
