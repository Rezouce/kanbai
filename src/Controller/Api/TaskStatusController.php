<?php

namespace App\Controller\Api;

use App\Domain\Developer\Exception\InactiveDeveloperException;
use App\Domain\Task\Exception\ArchivedTaskException;
use App\Domain\Task\Exception\BlockedTaskStatusChangeException;
use App\Domain\Task\Exception\InvalidStatusTransitionException;
use App\Domain\Task\Exception\ReopeningOutsideActiveSprintException;
use App\Domain\Task\Exception\StatusTransitionOutsideActiveSprintException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Repository\TaskRepository;
use App\Service\Task\TaskStatusTransition;
use App\Service\Task\TaskViewFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Task status change (TASK 040, authenticated, see access_control in security.yaml), logic in
 * App\Service\Task\TaskStatusTransition. Any developer may move any task.
 *
 * The body is {"status": "todo" | "in_progress" | "done"}. It is read as an array rather than
 * mapped with #[MapRequestPayload]: every invalid body must answer 422 {"error"}, which the
 * framework's default error body does not provide (same choice as TaskBacklogPositionController).
 */
#[Route('/api/tasks/{id}/status', requirements: ['id' => Requirement::DIGITS], format: 'json')]
final class TaskStatusController extends AbstractController
{
    public function __construct(
        private readonly TaskStatusTransition $transition,
        private readonly TaskRepository $tasks,
        private readonly TaskViewFactory $views,
    ) {
    }

    /**
     * 200 the task. 404 {"error"}: unknown task. 422 {"error"}: body not a JSON object, or
     * "status" missing or not one of the three values. 409 {"error"}: blocked task, forbidden
     * transition, or Done task outside an active sprint (no "code"); same 409 with "code":
     * "status_transition_outside_active_sprint" for any other task outside an active sprint. 403 {"error"}: deactivated actor
     * (auto-assignment). Nothing is changed on refusal.
     */
    #[Route('', name: 'api_task_status', methods: ['PUT'])]
    public function change(int $id, Request $request, #[CurrentUser] Developer $developer): JsonResponse
    {
        $task = $this->tasks->find($id);
        if (null === $task) {
            return $this->json(['error' => 'Task not found.', 'code' => TaskNotFoundException::CODE], Response::HTTP_NOT_FOUND);
        }

        try {
            $body = $request->toArray();
        } catch (JsonException) {
            return $this->json(['error' => 'The body must be a JSON object.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $value = $body['status'] ?? null;
        $target = \is_string($value) ? TaskStatus::tryFrom($value) : null;
        if (null === $target) {
            return $this->json(['error' => '"status" must be "todo", "in_progress" or "done".'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->transition->transition($task, $target, $developer);
        } catch (ArchivedTaskException $e) {
            // Only raised by the self-assignment of a To do -> In progress move (TASK 118).
            return $this->json(['error' => $e->getMessage(), 'code' => ArchivedTaskException::CODE], Response::HTTP_CONFLICT);
        } catch (StatusTransitionOutsideActiveSprintException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => StatusTransitionOutsideActiveSprintException::CODE], Response::HTTP_CONFLICT);
        } catch (BlockedTaskStatusChangeException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => BlockedTaskStatusChangeException::CODE], Response::HTTP_CONFLICT);
        } catch (InvalidStatusTransitionException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => InvalidStatusTransitionException::CODE], Response::HTTP_CONFLICT);
        } catch (ReopeningOutsideActiveSprintException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => ReopeningOutsideActiveSprintException::CODE], Response::HTTP_CONFLICT);
        } catch (InactiveDeveloperException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (TaskNotFoundException $e) {
            // Deleted since it was read above.
            return $this->json(['error' => $e->getMessage(), 'code' => TaskNotFoundException::CODE], Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->views->create($task));
    }
}
