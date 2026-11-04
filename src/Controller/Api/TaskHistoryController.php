<?php

namespace App\Controller\Api;

use App\Dto\TeamView;
use App\Entity\Blockage;
use App\Repository\TaskRepository;
use App\Service\Comment\CommentViewFactory;
use App\Service\Developer\DeveloperViewFactory;
use App\Service\Sprint\SprintOccurrenceViewFactory;
use App\Service\Task\TaskHistory;
use App\Service\Task\TaskHistoryEntry;
use App\Service\Task\TaskViewFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * History of a task (authenticated, read only). Logic in App\Service\Task\TaskHistory.
 */
final class TaskHistoryController extends AbstractController
{
    public function __construct(
        private readonly TaskHistory $history,
        private readonly TaskRepository $tasks,
        private readonly TaskViewFactory $taskViews,
        private readonly CommentViewFactory $commentViews,
        private readonly DeveloperViewFactory $developerViews,
        private readonly SprintOccurrenceViewFactory $occurrenceViews,
    ) {
    }

    /**
     * 200 {"task", "archive", "sprints": [{"sprint", "occurrence", "closingComment", "blockages"}],
     * "blockages"}: the sprints the task took part in (chronological order) and all its blockages
     * (archived tasks included). 404 {"error"}: unknown task.
     */
    #[Route('/api/tasks/{id}/history', name: 'api_task_history', requirements: ['id' => Requirement::DIGITS], methods: ['GET'], format: 'json')]
    public function show(int $id): JsonResponse
    {
        $task = $this->tasks->find($id);
        if (null === $task) {
            return $this->json(['error' => 'Task not found.'], Response::HTTP_NOT_FOUND);
        }

        $history = $this->history->forTask($task);

        $comments = [];
        foreach ($history->sprints as $index => $entry) {
            if (null !== $entry->closingComment) {
                $comments[$index] = $entry->closingComment;
            }
        }
        $commentViews = array_combine(array_keys($comments), $this->commentViews->createList(array_values($comments)));

        return $this->json([
            'task' => $this->taskViews->create($task),
            'archive' => $this->occurrenceViews->archive($task),
            'sprints' => array_map(fn (TaskHistoryEntry $entry, int $index): array => [
                'sprint' => [
                    'id' => $entry->occurrence->getSprint()->getId(),
                    'number' => $entry->occurrence->getSprint()->getNumber(),
                    'name' => $entry->occurrence->getSprint()->getName(),
                    'team' => TeamView::fromTeam($entry->occurrence->getSprint()->getTeam()),
                    'startedAt' => SprintOccurrenceViewFactory::formatDate($entry->occurrence->getSprint()->getStartedAt()),
                    'endedAt' => SprintOccurrenceViewFactory::formatDate($entry->occurrence->getSprint()->getEndedAt()),
                ],
                'occurrence' => $this->occurrenceViews->occurrence($entry->occurrence),
                'closingComment' => $commentViews[$index] ?? null,
                'blockages' => array_map($this->blockageJson(...), $entry->blockages),
            ], $history->sprints, array_keys($history->sprints)),
            'blockages' => array_map($this->blockageJson(...), $history->blockages),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function blockageJson(Blockage $blockage): array
    {
        $unblockedBy = $blockage->getUnblockedBy();

        return [
            'id' => $blockage->getId(),
            'comment' => $blockage->getComment(),
            'blockedAt' => SprintOccurrenceViewFactory::formatDate($blockage->getBlockedAt()),
            'blockedBy' => $this->developerViews->createSummary($blockage->getBlockedBy()),
            'unblockedAt' => SprintOccurrenceViewFactory::formatDate($blockage->getUnblockedAt()),
            'unblockedBy' => null === $unblockedBy ? null : $this->developerViews->createSummary($unblockedBy),
        ];
    }
}
