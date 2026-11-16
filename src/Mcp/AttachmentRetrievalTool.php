<?php

namespace App\Mcp;

use App\Service\Attachment\McpAttachmentRetrieval;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Symfony\Component\Filesystem\Exception\IOException;

/**
 * Returns one attachment by its ID with its content in base64, so that an agent can read the files
 * listed by get_task with the MCP token only.
 */
final readonly class AttachmentRetrievalTool
{
    public function __construct(
        private McpAttachmentRetrieval $retrieval,
        private ToolFailures $failures,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'get_attachment',
        description: 'Returns an attachment by its ID (as listed by get_task, for the task, its description, its DoD or its comments): its metadata (id, originalName, mimeType, size, context, uploadedBy, createdAt, url) and data, the file content in base64. Attachments of archived tasks and unknown attachments are not found.',
    )]
    #[Schema(additionalProperties: false)]
    public function __invoke(int $id): array
    {
        try {
            return $this->retrieval->retrieve($id) ?? throw new ToolCallException('Attachment not found.');
        } catch (ToolCallException $e) {
            throw $e;
        } catch (IOException $e) {
            throw new ToolCallException('Attachment not found.', 0, $e);
        } catch (\Throwable $e) {
            throw $this->failures->internal('get_attachment', $e);
        }
    }
}
