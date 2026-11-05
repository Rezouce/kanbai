<?php

namespace App\Controller\Api;

use App\Domain\Kanban\Exception\InvalidKanbanFilterException;
use App\Domain\Sprint\Exception\SprintNotClosedException;
use App\Domain\Sprint\Exception\SprintNotFoundException;
use App\Dto\TaskFilters;
use App\Service\Sprint\MeetingReport;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * HTML meeting view of a closed sprint (TASK 058; authenticated, read only). Logic in
 * App\Service\Sprint\MeetingReport.
 */
final class MeetingReportController extends AbstractController
{
    public function __construct(
        private readonly MeetingReport $meetingReport,
    ) {
    }

    /**
     * 200 {"sprint", "rows"} (see tests/Functional/MeetingReport/MeetingReportApiTest.php).
     * 404 {"error"}: unknown sprint. 409 {"error"}: the sprint is still active. 422 {"error"}:
     * invalid filter value.
     */
    #[Route('/api/sprints/{id}/meeting-report', name: 'api_sprint_meeting_report', requirements: ['id' => Requirement::DIGITS], methods: ['GET'], format: 'json')]
    public function show(int $id, Request $request): JsonResponse
    {
        try {
            $filters = TaskFilters::fromQueryString((string) $request->server->get('QUERY_STRING'));
        } catch (InvalidKanbanFilterException $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            return $this->json($this->meetingReport->get($id, $filters));
        } catch (SprintNotFoundException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        } catch (SprintNotClosedException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }
    }
}
