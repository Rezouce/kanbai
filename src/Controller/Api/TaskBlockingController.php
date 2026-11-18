<?php

namespace App\Controller\Api;

use App\Domain\Task\Exception\BlockCommentRequiredException;
use App\Domain\Task\Exception\DoneTaskCannotBeBlockedException;
use App\Domain\Task\Exception\TaskAlreadyBlockedException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Domain\Task\Exception\TaskNotInActiveSprintException;
use App\Entity\Developer;
use App\Repository\TaskRepository;
use App\Service\Task\TaskBlocking;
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
 * Task blocking (TASK 041, authenticated, see access_control in security.yaml), logic in
 * App\Service\Task\TaskBlocking. Any developer may block any task.
 *
 * The body is {"comment": string}. It is read as an array rather than mapped with
 * #[MapRequestPayload]: every invalid body must answer 422 {"error"}, which the framework's
 * default error body does not provide (same choice as TaskStatusController).
 */
#[Route('/api/tasks/{id}/block', requirements: ['id' => Requirement::DIGITS], format: 'json')]
final class TaskBlockingController extends AbstractController
{
    public function __construct(
        private readonly TaskBlocking $blocking,
        private readonly TaskRepository $tasks,
        private readonly TaskViewFactory $views,
    ) {
    }

    /**
     * 200 the task (the comment is not part of it: it lives in the task history). 404 {"error"}:
     * unknown task, or deleted while the request was running. 422 {"error"}: body not a JSON object, or "comment" missing, not a string or
     * blank. 409 {"error"}: Done task, task outside an active sprint, or task already blocked.
     * Nothing is recorded on refusal.
     */
    #[Route('', name: 'api_task_block', methods: ['POST'])]
    public function block(int $id, Request $request, #[CurrentUser] Developer $developer): JsonResponse
    {
        $task = $this->tasks->find($id);
        if (null === $task) {
            return $this->json(['error' => 'Task not found.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $body = $request->toArray();
        } catch (JsonException) {
            return $this->json(['error' => 'The body must be a JSON object.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $comment = $body['comment'] ?? null;
        if (!\is_string($comment)) {
            return $this->json(['error' => '"comment" is required to block a task.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->blocking->block($task, $developer, $comment);
        } catch (BlockCommentRequiredException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (DoneTaskCannotBeBlockedException|TaskNotInActiveSprintException|TaskAlreadyBlockedException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        } catch (TaskNotFoundException) {
            // Deleted since it was read above.
            return $this->json(['error' => 'Task not found.', 'code' => TaskNotFoundException::CODE], Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->views->create($task));
    }
}
