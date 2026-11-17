<?php

namespace App\Controller\Api;

use App\Domain\Task\Exception\ArchivedTaskException;
use App\Domain\Task\Exception\CreatorCannotApproveException;
use App\Domain\Task\Exception\TaskLockedAfterClosingException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Entity\Developer;
use App\Repository\TaskRepository;
use App\Service\Task\TaskApprovals;
use App\Service\Task\TaskViewFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Task approvals (authenticated, see access_control in security.yaml), logic in
 * App\Service\Task\TaskApprovals. A developer only approves and withdraws HIMSELF. Both return
 * 200 with the task JSON (App\Service\Task\TaskViewFactory). There is deliberately no route
 * acting on someone else's approval.
 */
#[Route('/api/tasks/{id}/approval', requirements: ['id' => Requirement::DIGITS], format: 'json')]
final class TaskApprovalController extends AbstractController
{
    public function __construct(
        private readonly TaskApprovals $approvals,
        private readonly TaskRepository $tasks,
        private readonly TaskViewFactory $views,
    ) {
    }

    /**
     * Idempotent. 404 {"error"}: unknown task, or deleted while waiting for the lock. 409
     * {"error"}: the actor is the creator; {"error", "code": "task_archived"}: the task is
     * archived; nothing is recorded.
     */
    #[Route('', name: 'api_task_approve', methods: ['POST'])]
    public function approve(int $id, #[CurrentUser] Developer $developer): JsonResponse
    {
        $task = $this->tasks->find($id);
        if (null === $task) {
            return $this->json(['error' => 'Task not found.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $this->approvals->approve($task, $developer);
        } catch (TaskLockedAfterClosingException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => TaskLockedAfterClosingException::CODE], Response::HTTP_CONFLICT);
        } catch (ArchivedTaskException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => ArchivedTaskException::CODE], Response::HTTP_CONFLICT);
        } catch (CreatorCannotApproveException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        } catch (TaskNotFoundException) {
            return $this->json(['error' => 'Task not found.'], Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->views->create($task));
    }

    /** No-op when not approved. 404 {"error"}: unknown task, or deleted meanwhile. 409 {"error", "code": "task_archived"}: task archived. */
    #[Route('', name: 'api_task_withdraw_approval', methods: ['DELETE'])]
    public function withdraw(int $id, #[CurrentUser] Developer $developer): JsonResponse
    {
        $task = $this->tasks->find($id);
        if (null === $task) {
            return $this->json(['error' => 'Task not found.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $this->approvals->withdraw($task, $developer);
        } catch (TaskLockedAfterClosingException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => TaskLockedAfterClosingException::CODE], Response::HTTP_CONFLICT);
        } catch (ArchivedTaskException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => ArchivedTaskException::CODE], Response::HTTP_CONFLICT);
        } catch (TaskNotFoundException) {
            return $this->json(['error' => 'Task not found.'], Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->views->create($task));
    }
}
