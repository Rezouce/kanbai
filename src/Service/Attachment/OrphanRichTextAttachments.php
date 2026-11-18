<?php

namespace App\Service\Attachment;

use App\Domain\Attachment\AttachmentContext;
use App\Domain\RichText\FileReferences;
use App\Entity\Attachment;
use App\Entity\Task;
use App\Repository\AttachmentRepository;
use App\Repository\CommentRepository;

/**
 * TASK 197: finds the attachments left behind by the rich text editor of a task, i.e. the files
 * of the "description" and "dod" contexts that no document references any more: neither the
 * description, nor the DoD, nor a comment of the task (TASK 114 reference rule). Attachments of
 * the "task" context (explicit files) and of comments are never orphans.
 *
 * Read only: the callers remove the rows (inside their transaction) and the files (after the
 * commit, AttachmentStorage::deleteFiles()). Removing an orphan is not a content change, so it
 * never resets the approvals.
 */
final class OrphanRichTextAttachments
{
    public function __construct(
        private readonly AttachmentRepository $attachments,
        private readonly CommentRepository $comments,
    ) {
    }

    /**
     * @param list<int>|null $onlyIds restricts the search to these attachment ids, null = every attachment of the task
     *
     * @return list<Attachment>
     */
    public function find(Task $task, ?array $onlyIds = null): array
    {
        $candidates = array_values(array_filter(
            $this->attachments->findDirectByTask($task),
            static fn (Attachment $attachment): bool => \in_array($attachment->getContext(), [AttachmentContext::Description, AttachmentContext::Dod], true)
                && (null === $onlyIds || \in_array($attachment->getId(), $onlyIds, true)),
        ));
        if ([] === $candidates) {
            return [];
        }

        $documents = [$task->getDescription(), $task->getDod()];
        foreach ($this->comments->findByTask($task) as $comment) {
            $documents[] = $comment->getContent();
        }

        return array_values(array_filter($candidates, static function (Attachment $attachment) use ($documents): bool {
            foreach ($documents as $document) {
                if (FileReferences::referencesAttachment($document, (int) $attachment->getId())) {
                    return false;
                }
            }

            return true;
        }));
    }
}
