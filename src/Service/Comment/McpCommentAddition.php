<?php

namespace App\Service\Comment;

use App\Domain\Attachment\Exception\InvalidFileDataException;
use App\Domain\Attachment\InlineFiles;
use App\Domain\Comment\Exception\EmptyCommentException;
use App\Domain\RichText\Exception\InvalidRichTextException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Dto\CommentView;
use App\Domain\Developer\Exception\InactiveDeveloperException;
use App\Entity\Developer;
use App\Repository\DeveloperRepository;
use App\Repository\TaskRepository;

/**
 * Adds a comment on behalf of the developer of the MCP token. Any non-archived task may be
 * commented (no assignment, no team rule); the rules of the comment itself stay in Comments.
 * Files arrive inline in base64 and become attachments of the new comment, in order.
 *
 * Concurrency (TASK 154): the archival check above is only a cheap pre-check; Comments::addWithFiles
 * repeats it under the team and task locks, and a task deleted or archived since the read raises
 * TaskNotFoundException, which this service turns into null like an unknown task. The author is
 * also checked active under these locks, on his row of the database (TASK 200): a developer
 * deactivated since the authentication of the request writes nothing (InactiveDeveloperException).
 */
final readonly class McpCommentAddition
{
    public function __construct(
        private TaskRepository $tasks,
        private Comments $comments,
        private CommentViewFactory $views,
        private DeveloperRepository $developers,
    ) {
    }

    /**
     * @param array<mixed>                                 $content TipTap JSON document
     * @param list<array{name: string, data: string}>|null $files
     *
     * @return CommentView|null null when the task does not exist or is archived
     *
     * @throws InvalidRichTextException
     * @throws EmptyCommentException
     * @throws InvalidFileDataException
     * @throws InactiveDeveloperException
     */
    public function add(int $taskId, Developer $author, array $content, ?array $files = null): ?CommentView
    {
        $task = $this->tasks->find($taskId);
        if (null === $task || $task->isArchived()) {
            return null;
        }

        try {
            $comment = $this->comments->addWithFiles($task, $author, $content, InlineFiles::decode($files), true, function () use ($author): void {
                // Under the locks, on the row of the database: the authenticated entity may be stale.
                if (!$this->developers->isActive((int) $author->getId())) {
                    throw InactiveDeveloperException::forDeveloper($author->getId());
                }
            });
        } catch (TaskNotFoundException) {
            return null;
        }

        return $this->views->create($comment);
    }
}
