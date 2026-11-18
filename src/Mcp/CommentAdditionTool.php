<?php

namespace App\Mcp;

use App\Domain\Attachment\Exception\InvalidFileDataException;
use App\Domain\Comment\Exception\EmptyCommentException;
use App\Domain\Developer\Exception\InactiveDeveloperException;
use App\Domain\RichText\Exception\InvalidRichTextException;
use App\Dto\CommentView;
use App\Entity\Developer;
use App\Service\Comment\McpCommentAddition;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Adds a comment to a task, on behalf of the developer authenticated by the MCP token (the author).
 */
final readonly class CommentAdditionTool
{
    public function __construct(
        private Security $security,
        private McpCommentAddition $addition,
        private ToolFailures $failures,
    ) {
    }

    /**
     * @param array<string, mixed>                         $content TipTap JSON document with some text
     * @param list<array{name: string, data: string}>|null $files
     */
    #[McpTool(
        name: 'add_comment',
        description: 'Adds a comment to a task by ID and returns it. Any non-archived task can be commented: no assignment is required, and the comment changes neither the assignees, the status, the blockage nor the approvals. content is a TipTap JSON document ({"type":"doc","content":[...]}) with some text or an image/attachment node. files optionally lists files, each stored as an attachment of the comment, in order: {"name": "logs.txt", "data": "<base64>"}. An image or attachment node of content references a file by its 0-based index in files: {"type":"image","attrs":{"fileIndex":0}}. Archived or unknown tasks are not found.',
    )]
    #[Schema(additionalProperties: false)]
    public function __invoke(
        int $id,
        #[Schema(definition: ['type' => 'object', 'description' => 'Comment: TipTap JSON document, required, with some text or an image/attachment node'])]
        array $content,
        #[Schema(definition: [
            'type' => ['array', 'null'],
            'description' => 'Files attached to the comment, in order',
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
    ): CommentView {
        $developer = $this->security->getUser();
        if (!$developer instanceof Developer) {
            throw new \LogicException('The MCP request is not authenticated as a developer.');
        }

        try {
            return $this->addition->add($id, $developer, $content, $files) ?? throw new ToolCallException('Task not found.');
        } catch (ToolCallException $e) {
            throw $e;
        } catch (InvalidRichTextException|EmptyCommentException|InvalidFileDataException|InactiveDeveloperException $e) {
            throw new ToolCallException($e->getMessage(), 0, $e);
        } catch (\Throwable $e) {
            throw $this->failures->internal('add_comment', $e, $developer);
        }
    }
}
