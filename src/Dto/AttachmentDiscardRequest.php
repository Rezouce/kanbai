<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/tasks/{id}/attachments/discard (TASK 197): {"attachmentIds": [int]}, the
 * attachments uploaded by the rich text editor during an edition that was cancelled. The list is
 * required (an empty one is fine); anything else than integers is a 422.
 */
final readonly class AttachmentDiscardRequest
{
    /**
     * @param list<int> $attachmentIds
     */
    public function __construct(
        #[Assert\NotNull]
        #[Assert\All([new Assert\Type('int')])]
        public ?array $attachmentIds = null,
    ) {
    }
}
