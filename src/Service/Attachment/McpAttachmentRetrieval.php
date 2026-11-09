<?php

namespace App\Service\Attachment;

use App\Repository\AttachmentRepository;

/**
 * Reading of one attachment by its ID for the MCP (TASK 105): the attachment JSON of the API
 * (AttachmentView) plus "data", the file content in base64. Same access rules as get_task: any
 * attachment (every context) of a task that exists and is not archived, whatever the teams of the
 * developer; an unknown attachment or one of an archived task is not returned. Changes nothing.
 */
final readonly class McpAttachmentRetrieval
{
    public function __construct(
        private AttachmentRepository $attachments,
        private AttachmentViewFactory $views,
        private AttachmentStorage $storage,
    ) {
    }

    /**
     * @return array<string, mixed>|null null when the attachment does not exist or its task is archived
     *
     * @throws \Symfony\Component\Filesystem\Exception\IOException when the stored file cannot be read
     */
    public function retrieve(int $id): ?array
    {
        $attachment = $this->attachments->find($id);
        if (null === $attachment || $attachment->getTask()->isArchived()) {
            return null;
        }

        return [
            ...get_object_vars($this->views->create($attachment)),
            'data' => base64_encode($this->storage->read($attachment)),
        ];
    }
}
