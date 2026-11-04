<?php

namespace App\Controller\Api;

use App\Domain\Sprint\Exception\SprintNotClosedException;
use App\Domain\Sprint\Exception\SprintNotFoundException;
use App\Dto\TeamView;
use App\Entity\Sprint;
use App\Repository\TeamRepository;
use App\Service\Comment\CommentViewFactory;
use App\Service\Developer\DeveloperViewFactory;
use App\Service\Sprint\ClosedSprintConsultation;
use App\Service\Sprint\ClosedSprintItem;
use App\Domain\Sprint\SprintClosingRule;
use App\Service\Task\TaskViewFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Consultation of the closed sprints (authenticated, read only; nothing reopens a sprint). Logic in
 * App\Service\Sprint\ClosedSprintConsultation.
 */
final class ClosedSprintController extends AbstractController
{
    private const string DATE_FORMAT = \DateTimeInterface::RFC3339_EXTENDED;

    public function __construct(
        private readonly ClosedSprintConsultation $consultation,
        private readonly TeamRepository $teams,
        private readonly TaskViewFactory $taskViews,
        private readonly CommentViewFactory $commentViews,
        private readonly DeveloperViewFactory $developerViews,
    ) {
    }

    /**
     * 200 {"team", "sprints": [{"id", "number", "name", "startedAt", "endedAt"}]}: every closed
     * sprint of the team, most recently closed first (archived teams included).
     * 404 {"error"}: unknown team.
     */
    #[Route('/api/teams/{id}/closed-sprints', name: 'api_team_closed_sprints', requirements: ['id' => Requirement::DIGITS], methods: ['GET'], format: 'json')]
    public function list(int $id): JsonResponse
    {
        $team = $this->teams->find($id);
        if (null === $team) {
            return $this->json(['error' => 'Team not found.'], Response::HTTP_NOT_FOUND);
        }

        return $this->json([
            'team' => TeamView::fromTeam($team),
            'sprints' => array_map(fn (Sprint $sprint): array => [
                'id' => $sprint->getId(),
                'number' => $sprint->getNumber(),
                'name' => $sprint->getName(),
                'startedAt' => self::formatDate($sprint->getStartedAt()),
                'endedAt' => self::formatDate($sprint->getEndedAt()),
            ], $this->consultation->listForTeam($team)),
        ]);
    }

    /**
     * 200 {"id", "number", "name", "team", "startedAt", "endedAt", "items": [{"task", "archive",
     * "occurrence", "closingComment"}]}, items in the order the tasks entered the sprint (see
     * App\Service\Sprint\ClosedSprintConsultation). 404 {"error"}: unknown sprint.
     * 409 {"error"}: the sprint is still active.
     */
    #[Route('/api/sprints/{id}', name: 'api_sprint_show', requirements: ['id' => Requirement::DIGITS], methods: ['GET'], format: 'json')]
    public function show(int $id): JsonResponse
    {
        try {
            $detail = $this->consultation->get($id);
        } catch (SprintNotFoundException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        } catch (SprintNotClosedException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        $sprint = $detail->sprint;
        $items = $detail->items;
        $tasks = array_map(static fn (ClosedSprintItem $item) => $item->occurrence->getTask(), $items);
        $taskViews = $this->taskViews->createMany($tasks);

        $comments = [];
        foreach ($items as $index => $item) {
            if (null !== $item->closingComment) {
                $comments[$index] = $item->closingComment;
            }
        }
        $commentViews = array_combine(array_keys($comments), $this->commentViews->createList(array_values($comments)));

        $result = [];
        foreach ($items as $index => $item) {
            $occurrence = $item->occurrence;
            $task = $occurrence->getTask();
            $archivedBy = $task->getArchivedBy();
            $result[] = [
                'task' => $taskViews[$index],
                'archive' => $task->isArchived() ? [
                    'archivedAt' => null === $task->getArchivedAt() ? null : self::formatDate($task->getArchivedAt()),
                    'archivedBy' => null === $archivedBy ? null : $this->developerViews->createSummary($archivedBy),
                    'comment' => $task->getArchiveComment(),
                ] : null,
                'occurrence' => [
                    'id' => $occurrence->getId(),
                    'addedAfterStart' => $occurrence->isAddedAfterStart(),
                    'addedAt' => self::formatDate($occurrence->getAddedAt()),
                    'statusAtStart' => $occurrence->getStatusAtStart()?->value,
                    'statusAtEnd' => $occurrence->getStatusAtEnd()?->value,
                    'plannedStoryPoints' => $occurrence->getPlannedStoryPoints(),
                    'initialTotalStoryPoints' => $occurrence->getInitialTotalStoryPoints(),
                    'expectedStatus' => $occurrence->getExpectedStatus()->value,
                    'typeAtEntry' => ['id' => $occurrence->getTypeAtEntry()->getId(), 'name' => $occurrence->getTypeAtEntry()->getName()],
                    'doneStoryPoints' => $occurrence->getDoneStoryPoints(),
                    'revisedRemainingStoryPoints' => $occurrence->getRevisedRemainingStoryPoints(),
                    'revisedTotalStoryPoints' => SprintClosingRule::revisedTotal($occurrence->getDoneStoryPoints(), $occurrence->getRevisedRemainingStoryPoints()),
                ],
                'closingComment' => $commentViews[$index] ?? null,
            ];
        }

        return $this->json([
            'id' => $sprint->getId(),
            'number' => $sprint->getNumber(),
            'name' => $sprint->getName(),
            'team' => TeamView::fromTeam($sprint->getTeam()),
            'startedAt' => self::formatDate($sprint->getStartedAt()),
            'endedAt' => self::formatDate($sprint->getEndedAt()),
            'items' => $result,
        ]);
    }

    private static function formatDate(?\DateTimeImmutable $date): ?string
    {
        return $date?->setTimezone(new \DateTimeZone('UTC'))->format(self::DATE_FORMAT);
    }
}
