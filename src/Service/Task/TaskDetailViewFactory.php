<?php

namespace App\Service\Task;

use App\Entity\Blockage;
use App\Entity\Developer;
use App\Entity\Task;
use App\Repository\AttachmentRepository;
use App\Repository\CommentRepository;
use App\Service\Attachment\AttachmentViewFactory;
use App\Service\Comment\CommentViewFactory;
use App\Service\Developer\DeveloperViewFactory;

/**
 * Task detail JSON (TASK 070): the task JSON of TaskViewFactory plus "approvals", "comments",
 * "attachments" (direct ones), "blockages" and "actions" (TaskActions, for the given developer).
 */
final class TaskDetailViewFactory
{
    public function __construct(
        private readonly TaskViewFactory $taskViews,
        private readonly DeveloperViewFactory $developerViews,
        private readonly CommentRepository $comments,
        private readonly CommentViewFactory $commentViews,
        private readonly AttachmentRepository $attachments,
        private readonly AttachmentViewFactory $attachmentViews,
        private readonly BlockageViewFactory $blockageViews,
        private readonly TaskActions $actions,
        private readonly ReadyForWork $readyForWork,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function create(Task $task, Developer $actor): array
    {
        $blockages = $task->getBlockages();
        usort($blockages, static fn (Blockage $a, Blockage $b): int => [$a->getBlockedAt(), $a->getId()] <=> [$b->getBlockedAt(), $b->getId()]);

        return [
            ...get_object_vars($this->taskViews->create($task)),
            'approvals' => array_map($this->developerViews->createSummary(...), array_values($this->readyForWork->countedApprovers($task))),
            'comments' => $this->commentViews->createList($this->comments->findByTask($task)),
            'attachments' => $this->attachmentViews->createList($this->attachments->findDirectByTask($task)),
            'blockages' => array_map($this->blockageViews->create(...), $blockages),
            'actions' => $this->actions->forTask($task, $actor),
        ];
    }
}
