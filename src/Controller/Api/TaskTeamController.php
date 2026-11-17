<?php

namespace App\Controller\Api;

use App\Domain\Task\Exception\ArchivedTaskException;
use App\Domain\Task\Exception\ConcurrentTaskTeamChangeException;
use App\Domain\Task\Exception\InvalidTaskTeamException;
use App\Domain\Task\Exception\InvalidTaskTypeException;
use App\Domain\Task\Exception\TaskLockedAfterClosingException;
use App\Domain\Task\Exception\TaskLockedInActiveSprintException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Dto\TaskTeamChangeRequest;
use App\Entity\Developer;
use App\Repository\TaskRepository;
use App\Repository\TaskTypeRepository;
use App\Repository\TeamRepository;
use App\Service\Task\TaskTeamChange;
use App\Service\Task\TaskViewFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Team change of a task (TASK 032, authenticated, see access_control in security.yaml), logic
 * in App\Service\Task\TaskTeamChange. Any developer, membership of either team not required.
 */
#[Route('/api/tasks/{id}/team', requirements: ['id' => Requirement::DIGITS], format: 'json')]
final class TaskTeamController extends AbstractController
{
    public function __construct(
        private readonly TaskTeamChange $teamChange,
        private readonly TaskRepository $tasks,
        private readonly TeamRepository $teams,
        private readonly TaskTypeRepository $taskTypes,
        private readonly TaskViewFactory $views,
    ) {
    }

    /**
     * 200 the task. 404 {"error"}: unknown task. 422: malformed body (#[MapRequestPayload]),
     * or {"error"}: unknown / archived / current team, type missing while the current one is
     * not associated with the new team, unknown / deleted / not associated type. 409
     * {"error"}: task in an active sprint; {"error", "code": "task_archived"}: task archived;
     * {"error", "code": "concurrent_modification"}: the task keeps changing team concurrently.
     * 404 also when the task is deleted while the request waits for its lock. Nothing is changed on refusal.
     */
    #[Route('', name: 'api_task_change_team', methods: ['POST'])]
    public function change(int $id, #[MapRequestPayload] TaskTeamChangeRequest $payload, #[CurrentUser] Developer $developer): JsonResponse
    {
        $task = $this->tasks->find($id);
        if (null === $task) {
            return $this->json(['error' => 'Task not found.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $teamId = (int) $payload->teamId;
            $team = $this->teams->find($teamId) ?? throw InvalidTaskTeamException::notFound($teamId);
            $type = null === $payload->typeId
                ? null
                : ($this->taskTypes->find($payload->typeId) ?? throw InvalidTaskTypeException::notFound($payload->typeId));

            $this->teamChange->move($task, $team, $type, $developer);
        } catch (InvalidTaskTeamException|InvalidTaskTypeException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (TaskLockedAfterClosingException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => TaskLockedAfterClosingException::CODE], Response::HTTP_CONFLICT);
        } catch (ArchivedTaskException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => ArchivedTaskException::CODE], Response::HTTP_CONFLICT);
        } catch (ConcurrentTaskTeamChangeException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => ConcurrentTaskTeamChangeException::CODE], Response::HTTP_CONFLICT);
        } catch (TaskLockedInActiveSprintException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => TaskLockedInActiveSprintException::CODE], Response::HTTP_CONFLICT);
        } catch (TaskNotFoundException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => TaskNotFoundException::CODE], Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->views->create($task));
    }
}
