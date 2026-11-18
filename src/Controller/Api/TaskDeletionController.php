<?php

namespace App\Controller\Api;

use App\Domain\ConfirmationRequiredException;
use App\Domain\Task\Exception\DeletionCommentRequiredException;
use App\Domain\Task\Exception\DoneTaskCannotBeDeletedException;
use App\Domain\Task\Exception\TaskAlreadyArchivedException;
use App\Domain\Task\Exception\TaskLockedInActiveSprintException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Dto\TaskDeletionRequest;
use App\Entity\Developer;
use App\Repository\TaskRepository;
use App\Service\Task\TaskDeletion;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Task deletion (TASK 034, authenticated, see access_control in security.yaml): any developer
 * may delete any task. Logic in App\Service\Task\TaskDeletion (archived instead of deleted
 * when the task has taken part in a sprint).
 */
#[Route('/api/tasks', format: 'json')]
final class TaskDeletionController extends AbstractController
{
    public function __construct(
        private readonly TaskDeletion $deletion,
        private readonly TaskRepository $tasks,
    ) {
    }

    /**
     * 204 archived or physically deleted. Body {"confirmed": true, "comment"?: string}
     * (App\Dto\TaskDeletionRequest): 422 {"error"} without the boolean "confirmed": true (checked
     * after the business refusals); the comment is mandatory for an archiving (422 {"error"}
     * when missing or blank), ignored otherwise. 409 {"error"}: archived, Done, or in an active sprint. 404
     * unknown task (or deleted while the request was running). Nothing is changed on refusal.
     */
    #[Route('/{id}', name: 'api_task_delete', requirements: ['id' => Requirement::DIGITS], methods: ['DELETE'])]
    public function delete(int $id, #[CurrentUser] Developer $developer, #[MapRequestPayload] ?TaskDeletionRequest $payload = null): Response
    {
        $task = $this->tasks->find($id);
        if (null === $task) {
            return $this->json(['error' => 'Task not found.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $this->deletion->delete($task, $developer, $payload?->comment, true === $payload?->confirmed);
        } catch (TaskAlreadyArchivedException|DoneTaskCannotBeDeletedException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        } catch (TaskLockedInActiveSprintException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => TaskLockedInActiveSprintException::CODE], Response::HTTP_CONFLICT);
        } catch (DeletionCommentRequiredException|ConfirmationRequiredException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (TaskNotFoundException) {
            // Deleted since it was read above.
            return $this->json(['error' => 'Task not found.', 'code' => TaskNotFoundException::CODE], Response::HTTP_NOT_FOUND);
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
