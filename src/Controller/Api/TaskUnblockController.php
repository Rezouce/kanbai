<?php

namespace App\Controller\Api;

use App\Domain\Developer\Exception\InactiveDeveloperException;
use App\Domain\Task\Exception\ArchivedTaskException;
use App\Domain\Task\Exception\TaskNotBlockedException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Domain\Task\Exception\UnblockAssignmentRequiredException;
use App\Domain\Task\UnblockAssignment;
use App\Entity\Developer;
use App\Repository\TaskRepository;
use App\Service\Task\TaskUnblocking;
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
 * Task unblocking (TASK 042, authenticated, see access_control in security.yaml), logic in
 * App\Service\Task\TaskUnblocking. Only an assignee unblocks; a non-assignee sends the choice
 * made in the frontend prompt (assign himself or replace the first assignee).
 *
 * The optional body is {"assignment": null | "self" | "replace_first"}. It is read as an array
 * rather than mapped with #[MapRequestPayload]: an invalid body must answer 422 {"error"}, which
 * the framework's default error body does not provide (same choice as TaskStatusController).
 */
#[Route('/api/tasks/{id}/unblock', requirements: ['id' => Requirement::DIGITS], format: 'json')]
final class TaskUnblockController extends AbstractController
{
    public function __construct(
        private readonly TaskUnblocking $unblocking,
        private readonly TaskRepository $tasks,
        private readonly TaskViewFactory $views,
    ) {
    }

    /**
     * 200 the task. 404 {"error"}: unknown task. 422 {"error"}: body not a JSON object, or
     * "assignment" not null, "self" or "replace_first". 409 {"error", "code": "task_not_blocked"}.
     * 409 {"error", "code": "assignment_choice_required", "options"}: the caller is not assigned
     * and has no usable choice. 403 {"error"}: deactivated caller taking an assignment.
     * 409 {"error", "code": "task_archived"}: the task is archived (read only, TASK 147).
     * Nothing is changed on refusal.
     */
    #[Route('', name: 'api_task_unblock', methods: ['POST'])]
    public function unblock(int $id, Request $request, #[CurrentUser] Developer $developer): JsonResponse
    {
        $task = $this->tasks->find($id);
        if (null === $task) {
            return $this->json(['error' => 'Task not found.'], Response::HTTP_NOT_FOUND);
        }

        $assignment = null;
        if ('' !== $request->getContent()) {
            try {
                $body = $request->toArray();
            } catch (JsonException) {
                return $this->json(['error' => 'The body must be a JSON object.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $value = $body['assignment'] ?? null;
            if (null !== $value) {
                $assignment = \is_string($value) ? UnblockAssignment::tryFrom($value) : null;
                if (null === $assignment) {
                    return $this->json(['error' => '"assignment" must be null, "self" or "replace_first".'], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            }
        }

        try {
            $this->unblocking->unblock($task, $developer, $assignment);
        } catch (ArchivedTaskException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => ArchivedTaskException::CODE], Response::HTTP_CONFLICT);
        } catch (TaskNotBlockedException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => 'task_not_blocked'], Response::HTTP_CONFLICT);
        } catch (UnblockAssignmentRequiredException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => 'assignment_choice_required', 'options' => $e->getOptions()], Response::HTTP_CONFLICT);
        } catch (InactiveDeveloperException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (TaskNotFoundException $e) {
            // Deleted since it was read above.
            return $this->json(['error' => $e->getMessage(), 'code' => TaskNotFoundException::CODE], Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->views->create($task));
    }
}
