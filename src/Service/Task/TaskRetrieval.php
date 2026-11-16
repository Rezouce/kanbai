<?php

namespace App\Service\Task;

use App\Dto\AttachmentView;
use App\Dto\CommentView;
use App\Dto\ProjectView;
use App\Entity\Developer;
use App\Repository\SprintOccurrenceRepository;
use App\Repository\TaskRepository;

/**
 * Retrieval of one task by its ID for the MCP (TASK 179): the task detail JSON of
 * TaskDetailViewFactory, adapted to an agent:
 * - the full project information (ProjectView) in place of the {"id", "name"} of the API;
 * - no "actions" (they describe interface actions the MCP does not offer);
 * - "inActiveSprint" and "availableTools": the MCP tools (start_task, finish_task, in this order)
 *   that would succeed for the developer, per McpTaskStart::canStart() and McpTaskFinish::canFinish();
 * - attachments (direct and of each comment) without "url" (it points under /api, out of reach of
 *   the MCP token): their "id" is the argument of get_attachment. The API JSON is unchanged.
 * Not limited to the teams of the developer; an unknown or archived task is not returned.
 */
final readonly class TaskRetrieval
{
    public function __construct(
        private TaskRepository $tasks,
        private TaskDetailViewFactory $detailViews,
        private SprintOccurrenceRepository $occurrences,
    ) {
    }

    /**
     * @return array<string, mixed>|null null when the task does not exist or is archived
     */
    public function retrieve(int $id, Developer $developer): ?array
    {
        $task = $this->tasks->find($id);
        if (null === $task || $task->isArchived()) {
            return null;
        }

        $detail = $this->detailViews->create($task, $developer);
        unset($detail['actions']);

        $inActiveSprint = $this->occurrences->isInActiveSprint($task);
        $availableTools = [];
        if (McpTaskStart::canStart($task, $developer, $inActiveSprint, $task->getTeam()->hasMember($developer))) {
            $availableTools[] = 'start_task';
        }
        if (McpTaskFinish::canFinish($task, $developer, $inActiveSprint)) {
            $availableTools[] = 'finish_task';
        }

        return [
            ...$detail,
            'attachments' => self::withoutUrls($detail['attachments']),
            'comments' => array_map(static fn (CommentView $comment): array => [
                ...get_object_vars($comment),
                'attachments' => self::withoutUrls($comment->attachments),
            ], $detail['comments']),
            'project' => ProjectView::fromProject($task->getProject()),
            'inActiveSprint' => $inActiveSprint,
            'availableTools' => $availableTools,
        ];
    }

    /**
     * @param list<AttachmentView> $attachments
     *
     * @return list<array<string, mixed>>
     */
    private static function withoutUrls(array $attachments): array
    {
        return array_map(static function (AttachmentView $attachment): array {
            $json = get_object_vars($attachment);
            unset($json['url']);

            return $json;
        }, $attachments);
    }
}
