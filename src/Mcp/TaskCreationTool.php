<?php

namespace App\Mcp;

use App\Domain\Attachment\Exception\InvalidFileDataException;
use App\Domain\Developer\Exception\InactiveDeveloperException;
use App\Domain\RichText\Exception\InvalidRichTextException;
use App\Domain\Task\Exception\InvalidTaskProjectException;
use App\Domain\Task\Exception\InvalidTaskTeamException;
use App\Domain\Task\Exception\InvalidTaskTitleException;
use App\Domain\Task\Exception\InvalidTaskTypeException;
use App\Dto\TaskView;
use App\Entity\Developer;
use App\Service\Task\McpTaskCreation;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Creates a task in the backlog of one of the authenticated developer's teams. Acts on behalf of
 * the developer authenticated by the MCP token (the creator).
 */
final readonly class TaskCreationTool
{
    public function __construct(
        private Security $security,
        private McpTaskCreation $creation,
        private ToolFailures $failures,
    ) {
    }

    /**
     * @param array<string, mixed>      $dod         TipTap JSON document with some text
     * @param array<string, mixed>|null $description TipTap JSON document
     */
    #[McpTool(
        name: 'create_task',
        description: 'Creates a task in the backlog (status To do, first position of the team backlog, no assignee, no story points) and returns it with its id. The team must be one of your active teams, the type associated with that team and the project active (see prepare_task_creation). description and dod are TipTap JSON documents ({"type":"doc","content":[...]}); the dod is required and must contain some text (an image alone is not a dod). files optionally lists files {"name","data": base64}; an image or attachment node of the description or the dod references one by its 0-based index in files ({"type":"image","attrs":{"fileIndex":0}}); a file referenced by the description or the dod is attached to it (a file referenced by both is sent once and attached to each, as two attachments), an unreferenced file is attached to the task. storyPoints, assignees and projectName are not accepted.',
    )]
    #[Schema(additionalProperties: false)]
    public function __invoke(
        string $title,
        int $teamId,
        int $typeId,
        int $projectId,
        #[Schema(definition: ['type' => 'object', 'description' => 'Definition of done: TipTap JSON document, required, non-empty'])]
        array $dod,
        #[Schema(definition: ['type' => ['object', 'null'], 'description' => 'Description: TipTap JSON document, optional'])]
        ?array $description = null,
        #[Schema(definition: [
            'type' => ['array', 'null'],
            'description' => 'Files of the task, in order. An image/attachment node of description or dod references one by index: {"type":"image","attrs":{"fileIndex":0}}',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'description' => 'File name'],
                    'data' => ['type' => 'string', 'description' => 'Base64-encoded file content'],
                ],
                'required' => ['name', 'data'],
                'additionalProperties' => false,
            ],
        ])]
        ?array $files = null,
    ): TaskView {
        $developer = $this->security->getUser();
        if (!$developer instanceof Developer) {
            throw new \LogicException('The MCP request is not authenticated as a developer.');
        }

        try {
            return $this->creation->create($developer, $title, $teamId, $typeId, $projectId, $dod, $description, $files);
        } catch (InvalidTaskTitleException|InvalidTaskProjectException|InvalidTaskTeamException|InvalidTaskTypeException|InvalidRichTextException|InvalidFileDataException|InactiveDeveloperException $e) {
            throw new ToolCallException($e->getMessage(), 0, $e);
        } catch (\Throwable $e) {
            throw $this->failures->internal('create_task', $e, $developer);
        }
    }
}
