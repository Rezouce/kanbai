<?php

namespace App\Controller\Api;

use App\Domain\Sprint\Exception\EmptySprintSelectionException;
use App\Domain\Sprint\Exception\InvalidSprintStartTaskException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\SprintSelectionChangedException;
use App\Domain\Sprint\Exception\SprintStartRefusedException;
use App\Domain\Sprint\Exception\TeamHasActiveSprintException;
use App\Dto\SprintStartValidationRequest;
use App\Dto\TeamView;
use App\Entity\SprintOccurrence;
use App\Repository\SprintOccurrenceRepository;
use App\Repository\TeamRepository;
use App\Service\Sprint\SprintStart;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Manual start of a sprint (authenticated). Logic in App\Service\Sprint\SprintStart.
 */
final class SprintStartController extends AbstractController
{
    private const string DATE_FORMAT = \DateTimeInterface::RFC3339_EXTENDED;

    public function __construct(
        private readonly SprintStart $sprintStart,
        private readonly TeamRepository $teams,
        private readonly SprintOccurrenceRepository $occurrences,
    ) {
    }

    /**
     * Body as POST /api/teams/{id}/sprint-start-validation. 201 {"id", "number", "name", "team",
     * "startedAt", "endedAt", "taskIds", "excludedTaskIds"} (taskIds = the tasks that entered the sprint,
     * excludedTaskIds = the selected tasks without required story points, left out, both in backlog
     * order). 404 {"error"}: unknown team. 422: malformed body, or {"error"}: archived team, a task not
     * in the backlog, no task, start refused by the validation (a task not Ready for work, every task excluded). 409 {"error"}: the team has an active sprint; 409 {"error", "code": "sprint_selection_changed"} (TASK 186): the submitted tasks are no longer the
     * top of the team backlog down to the last one (TASK 164: a task skipped, Ready or not, or the backlog reordered; checked after the 422 refusals).
     */
    #[Route('/api/teams/{id}/sprints', name: 'api_team_sprint_start', requirements: ['id' => Requirement::DIGITS], methods: ['POST'], format: 'json')]
    public function start(int $id, #[MapRequestPayload] SprintStartValidationRequest $payload): JsonResponse
    {
        if (null === $this->teams->find($id)) {
            return $this->json(['error' => 'Team not found.'], Response::HTTP_NOT_FOUND);
        }

        $planned = [];
        foreach ($payload->tasks as $entry) {
            $planned[(int) $entry->taskId] = $entry->storyPoints;
        }

        try {
            $outcome = $this->sprintStart->startWithExclusions($id, $planned, $payload->confirmMissingStoryPoints, $payload->confirmCapacityWarning);
        } catch (InvalidSprintTeamException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (InvalidSprintStartTaskException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => InvalidSprintStartTaskException::CODE], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (EmptySprintSelectionException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => EmptySprintSelectionException::CODE], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (SprintStartRefusedException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => SprintStartRefusedException::CODE], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (TeamHasActiveSprintException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => TeamHasActiveSprintException::CODE], Response::HTTP_CONFLICT);
        } catch (SprintSelectionChangedException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => SprintSelectionChangedException::CODE], Response::HTTP_CONFLICT);
        }

        $sprint = $outcome->sprint;
        $utc = new \DateTimeZone('UTC');
        $occurrences = $this->occurrences->findBySprint($sprint);
        usort($occurrences, static fn (SprintOccurrence $a, SprintOccurrence $b): int => [$a->getTask()->getBacklogPosition(), $a->getTask()->getId()] <=> [$b->getTask()->getBacklogPosition(), $b->getTask()->getId()]);

        return $this->json([
            'id' => $sprint->getId(),
            'number' => $sprint->getNumber(),
            'name' => $sprint->getName(),
            'team' => TeamView::fromTeam($sprint->getTeam()),
            'startedAt' => $sprint->getStartedAt()->setTimezone($utc)->format(self::DATE_FORMAT),
            'endedAt' => $sprint->getEndedAt()?->setTimezone($utc)->format(self::DATE_FORMAT),
            'taskIds' => array_map(static fn (SprintOccurrence $occurrence): int => (int) $occurrence->getTask()->getId(), $occurrences),
            'excludedTaskIds' => $outcome->excludedTaskIds,
        ], Response::HTTP_CREATED);
    }
}
