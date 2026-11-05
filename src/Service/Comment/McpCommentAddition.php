<?php

namespace App\Service\Comment;

use App\Domain\Attachment\Exception\InvalidFileDataException;
use App\Domain\Comment\Exception\EmptyCommentException;
use App\Domain\RichText\Exception\InvalidRichTextException;
use App\Dto\CommentView;
use App\Entity\Developer;
use App\Repository\TaskRepository;

/**
 * Adds a comment on behalf of the developer of the MCP token. Any non-archived task may be
 * commented (no assignment, no team rule); the rules of the comment itself stay in Comments.
 * Files arrive inline in base64 and become attachments of the new comment, in order.
 */
final readonly class McpCommentAddition
{
    public function __construct(
        private TaskRepository $tasks,
        private Comments $comments,
        private CommentViewFactory $views,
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
     */
    public function add(int $taskId, Developer $author, array $content, ?array $files = null): ?CommentView
    {
        $task = $this->tasks->find($taskId);
        if (null === $task || $task->isArchived()) {
            return null;
        }

        $decoded = [];
        foreach ($files ?? [] as $file) {
            $bytes = base64_decode($file['data'], true);
            if (false === $bytes) {
                throw InvalidFileDataException::forFile($file['name']);
            }
            $decoded[] = ['name' => $file['name'], 'content' => $bytes];
        }

        return $this->views->create($this->comments->addWithFiles($task, $author, $content, $decoded));
    }
}
