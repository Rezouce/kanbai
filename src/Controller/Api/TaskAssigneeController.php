<?php

namespace App\Controller\Api;

use App\Domain\Developer\Exception\InactiveDeveloperException;
use App\Domain\Task\Exception\ArchivedTaskException;
use App\Domain\Task\Exception\BlockedTaskAssignmentChangeException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Entity\Developer;
use App\Repository\DeveloperRepository;
use App\Repository\TaskRepository;
use App\Service\Task\TaskAssignments;
use App\Service\Task\TaskViewFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Task assignees (authenticated, see access_control in security.yaml), logic in
 * App\Service\Task\TaskAssignments. A developer only assigns himself; any developer removes
 * any assignee. Both return 200 with the task JSON (App\Service\Task\TaskViewFactory).
 * There is deliberately no route assigning someone else. A blocked task refuses any actual
 * change of its assignees: 409 {"error"} (TASK 043). An archived task refuses any call: 409
 * {"error", "code": "task_archived"} (TASK 118).
 */
#[Route('/api/tasks/{id}/assignees', requirements: ['id' => Requirement::DIGITS], format: 'json')]
final class TaskAssigneeController extends AbstractController
{
    public function __construct(
        private readonly TaskAssignments $assignments,
        private readonly TaskRepository $tasks,
        private readonly DeveloperRepository $developers,
        private readonly TaskViewFactory $views,
    ) {
    }

    /** Idempotent. 404 {"error"}: unknown task. */
    #[Route('/me', name: 'api_task_assign_self', methods: ['POST'])]
    public function assignSelf(int $id, #[CurrentUser] Developer $developer): JsonResponse
    {
        $task = $this->tasks->find($id);
        if (null === $task) {
            return $this->json(['error' => 'Task not found.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $this->assignments->assignSelf($task, $developer);
        } catch (InactiveDeveloperException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (ArchivedTaskException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => ArchivedTaskException::CODE], Response::HTTP_CONFLICT);
        } catch (BlockedTaskAssignmentChangeException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        } catch (TaskNotFoundException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => TaskNotFoundException::CODE], Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->views->create($task));
    }

    /** No-op when not assigned. 404 {"error"}: unknown task or developer. */
    #[Route('/{developerId}', name: 'api_task_unassign', requirements: ['developerId' => Requirement::DIGITS], methods: ['DELETE'])]
    public function unassign(int $id, int $developerId, #[CurrentUser] Developer $developer): JsonResponse
    {
        $task = $this->tasks->find($id);
        if (null === $task) {
            return $this->json(['error' => 'Task not found.'], Response::HTTP_NOT_FOUND);
        }
        $assignee = $this->developers->find($developerId);
        if (null === $assignee) {
            return $this->json(['error' => 'Developer not found.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $this->assignments->unassign($task, $assignee, $developer);
        } catch (InactiveDeveloperException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (ArchivedTaskException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => ArchivedTaskException::CODE], Response::HTTP_CONFLICT);
        } catch (BlockedTaskAssignmentChangeException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        } catch (TaskNotFoundException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => TaskNotFoundException::CODE], Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->views->create($task));
    }
}
