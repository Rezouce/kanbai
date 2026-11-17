<?php

namespace App\Controller\Api;

use App\Domain\ConfirmationRequiredException;
use App\Domain\Sprint\Exception\InvalidSprintClosingTaskException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\NoActiveSprintException;
use App\Domain\Sprint\Exception\SprintClosingRefusedException;
use App\Dto\SprintClosingRequest;
use App\Dto\TeamView;
use App\Entity\Developer;
use App\Entity\SprintOccurrence;
use App\Repository\SprintOccurrenceRepository;
use App\Repository\TeamRepository;
use App\Service\Sprint\SprintClosing;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Definitive closing of the active sprint (authenticated). Logic in App\Service\Sprint\SprintClosing.
 */
final class SprintClosingController extends AbstractController
{
    private const string DATE_FORMAT = \DateTimeInterface::RFC3339_EXTENDED;

    public function __construct(
        private readonly SprintClosing $sprintClosing,
        private readonly TeamRepository $teams,
        private readonly SprintOccurrenceRepository $occurrences,
    ) {
    }

    /**
     * Body as POST /api/teams/{id}/active-sprint/closing-validation plus the boolean
     * "confirmed": true (App\Dto\SprintClosingRequest), checked last (422 {"error"} otherwise). 200 {"id", "number", "name",
     * "team", "startedAt", "endedAt", "taskIds"} (taskIds in the order the tasks entered the
     * sprint). 404 {"error"}: unknown team. 409 {"error"}: no active sprint. 422: malformed body,
     * or {"error"}: a task not in the active sprint, closing refused. The active sprint of an
     * archived team can be closed (TASK 184).
     */
    #[Route('/api/teams/{id}/active-sprint/closing', name: 'api_team_sprint_close', requirements: ['id' => Requirement::DIGITS], methods: ['POST'], format: 'json')]
    public function close(int $id, #[CurrentUser] Developer $developer, #[MapRequestPayload] SprintClosingRequest $payload): JsonResponse
    {
        if (null === $this->teams->find($id)) {
            return $this->json(['error' => 'Team not found.'], Response::HTTP_NOT_FOUND);
        }

        $entries = [];
        foreach ($payload->tasks as $entry) {
            $entries[(int) $entry->taskId] = ['done' => $entry->doneStoryPoints, 'remaining' => $entry->remainingStoryPoints, 'comment' => $entry->comment];
        }

        try {
            $sprint = $this->sprintClosing->close($id, $entries, $developer, true === $payload->confirmed);
        } catch (InvalidSprintTeamException|ConfirmationRequiredException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (InvalidSprintClosingTaskException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => InvalidSprintClosingTaskException::CODE], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (SprintClosingRefusedException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => SprintClosingRefusedException::CODE], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (NoActiveSprintException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => NoActiveSprintException::CODE], Response::HTTP_CONFLICT);
        }

        $utc = new \DateTimeZone('UTC');

        return $this->json([
            'id' => $sprint->getId(),
            'number' => $sprint->getNumber(),
            'name' => $sprint->getName(),
            'team' => TeamView::fromTeam($sprint->getTeam()),
            'startedAt' => $sprint->getStartedAt()->setTimezone($utc)->format(self::DATE_FORMAT),
            'endedAt' => $sprint->getEndedAt()?->setTimezone($utc)->format(self::DATE_FORMAT),
            'taskIds' => array_map(static fn (SprintOccurrence $occurrence): int => (int) $occurrence->getTask()->getId(), $this->occurrences->findBySprint($sprint)),
        ]);
    }
}
