<?php

namespace App\Controller\Api;

use App\Domain\Task\Exception\ArchivedTaskException;
use App\Domain\Task\Exception\BacklogMoveImpossibleException;
use App\Domain\Task\Exception\ConcurrentTaskTeamChangeException;
use App\Domain\Task\Exception\InvalidBacklogReferenceException;
use App\Domain\Task\Exception\TaskAlreadyArchivedException;
use App\Domain\Task\Exception\TaskLockedInActiveSprintException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Entity\Developer;
use App\Entity\Task;
use App\Repository\TaskRepository;
use App\Service\Task\BacklogReordering;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Backlog reordering of a task (TASK 036, authenticated, see access_control in security.yaml),
 * logic in App\Service\Task\BacklogReordering. Any developer, membership not required.
 *
 * The body holds EXACTLY ONE target: {"position": "top"|"bottom"}, {"beforeTaskId": int} or
 * {"afterTaskId": int}. The body is a union of shapes, where a null value and an absent key
 * must be told apart: it is read as an array and checked here rather than mapped.
 */
#[Route('/api/tasks/{id}/backlog-position', requirements: ['id' => Requirement::DIGITS], format: 'json')]
final class TaskBacklogPositionController extends AbstractController
{
    private const array TARGET_KEYS = ['position', 'beforeTaskId', 'afterTaskId'];

    public function __construct(
        private readonly BacklogReordering $reordering,
        private readonly TaskRepository $tasks,
    ) {
    }

    /**
     * 200 {"items": [{"id", "backlogPosition"}]}: the team backlog after the move, ordered by
     * position. 404 {"error"}: unknown task, or deleted while the request was running. 422 {"error"}: malformed body, or unknown reference;
     * {"error", "code": "invalid_backlog_reference"}: invalid reference. 409 {"error", "code"}: the
     * task is archived ("task_archived"), in an active sprint ("task_locked_in_active_sprint") or the
     * move would land between two tasks of the active sprint ("backlog_move_impossible");
     * "concurrent_modification": the task keeps changing team concurrently. Nothing is changed
     * on refusal.
     */
    #[Route('', name: 'api_task_backlog_position', methods: ['PUT'])]
    public function move(int $id, Request $request, #[CurrentUser] Developer $developer): JsonResponse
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

        if (1 !== \count($body) || !\in_array($key = (string) array_key_first($body), self::TARGET_KEYS, true)) {
            return $this->json(['error' => 'The body must hold exactly one of "position", "beforeTaskId" or "afterTaskId".'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $value = $body[$key];

        if ('position' === $key && !\in_array($value, ['top', 'bottom'], true)) {
            return $this->json(['error' => '"position" must be "top" or "bottom".'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ('position' !== $key && !\is_int($value)) {
            return $this->json(['error' => \sprintf('"%s" must be an integer task id.', $key)], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $reference = null;
        if ('position' !== $key) {
            $reference = $this->tasks->find($value);
            if (null === $reference) {
                return $this->json(['error' => 'The reference task does not exist.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        try {
            $this->apply($task, $key, $value, $reference, $developer);
        } catch (InvalidBacklogReferenceException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => InvalidBacklogReferenceException::CODE], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (ConcurrentTaskTeamChangeException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => ConcurrentTaskTeamChangeException::CODE], Response::HTTP_CONFLICT);
        } catch (TaskAlreadyArchivedException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => ArchivedTaskException::CODE], Response::HTTP_CONFLICT);
        } catch (TaskLockedInActiveSprintException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => TaskLockedInActiveSprintException::CODE], Response::HTTP_CONFLICT);
        } catch (BacklogMoveImpossibleException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => BacklogMoveImpossibleException::CODE], Response::HTTP_CONFLICT);
        } catch (TaskNotFoundException) {
            // Deleted since it was read above.
            return $this->json(['error' => 'Task not found.', 'code' => TaskNotFoundException::CODE], Response::HTTP_NOT_FOUND);
        }

        return $this->json(['items' => $this->reordering->positions($task->getTeam())]);
    }

    private function apply(Task $task, string $key, mixed $value, ?Task $reference, Developer $developer): void
    {
        if ('position' === $key) {
            if ('top' === $value) {
                $this->reordering->moveToTop($task, $developer);
            } else {
                $this->reordering->moveToBottom($task, $developer);
            }

            return;
        }

        if ('beforeTaskId' === $key) {
            $this->reordering->moveBefore($task, $reference, $developer);
        } else {
            $this->reordering->moveAfter($task, $reference, $developer);
        }
    }
}
