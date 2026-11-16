<?php

namespace App\Controller\Api;

use App\Domain\ConfirmationRequiredException;
use App\Domain\TaskType\Exception\DeletedTaskTypeException;
use App\Domain\TaskType\Exception\InvalidReplacementTaskTypeException;
use App\Domain\TaskType\Exception\TaskTypeInUseException;
use App\Domain\TaskType\Exception\TaskTypeNameAlreadyUsedException;
use App\Dto\TaskTypeDeletionImpactView;
use App\Dto\TaskTypeDeletionRequest;
use App\Dto\TaskTypeRequest;
use App\Dto\TaskTypeView;
use App\Entity\TaskType;
use App\Service\TaskType\TaskTypeDeletion;
use App\Service\TaskType\TaskTypeGlobalDeletion;
use App\Service\TaskType\TaskTypeManagement;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Global task types (authenticated, see access_control in security.yaml). Any developer may
 * manage any type. Soft-deleted types are not found (deletion is definitive, no restore).
 * Logic in App\Service\TaskType\TaskTypeManagement, TaskTypeDeletion and
 * TaskTypeGlobalDeletion.
 */
#[Route('/api/task-types', format: 'json')]
final class TaskTypeController extends AbstractController
{
    private const string NOT_FOUND = 'Task type not found.';
    private const string REPLACEMENT_NOT_FOUND = 'Replacement task type not found.';

    public function __construct(
        private readonly TaskTypeManagement $taskTypes,
        private readonly TaskTypeDeletion $deletion,
        private readonly TaskTypeGlobalDeletion $globalDeletion,
    ) {
    }

    /** Non-deleted types ordered by name. */
    #[Route('', name: 'api_task_type_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return $this->json(array_map(TaskTypeView::fromTaskType(...), $this->taskTypes->list()));
    }

    #[Route('/{id}', name: 'api_task_type_show', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function show(int $id): JsonResponse
    {
        $taskType = $this->taskTypes->find($id);
        if (null === $taskType) {
            return $this->notFound();
        }

        return $this->json(TaskTypeView::fromTaskType($taskType));
    }

    #[Route('', name: 'api_task_type_create', methods: ['POST'])]
    public function create(#[MapRequestPayload] TaskTypeRequest $request): JsonResponse
    {
        try {
            $taskType = $this->taskTypes->create($request->name);
        } catch (ValidationFailedException $e) {
            return $this->json($e->getViolations(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (TaskTypeNameAlreadyUsedException $e) {
            return $this->conflict($e);
        }

        return $this->json(TaskTypeView::fromTaskType($taskType), Response::HTTP_CREATED);
    }

    /** Rename: {"name"} required. 422/409 change nothing. */
    #[Route('/{id}', name: 'api_task_type_update', requirements: ['id' => Requirement::DIGITS], methods: ['PATCH'])]
    public function update(int $id, #[MapRequestPayload] TaskTypeRequest $request): JsonResponse
    {
        $taskType = $this->taskTypes->find($id);
        if (null === $taskType) {
            return $this->notFound();
        }

        try {
            $this->taskTypes->rename($taskType, $request->name);
        } catch (ValidationFailedException $e) {
            return $this->json($e->getViolations(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (TaskTypeNameAlreadyUsedException $e) {
            return $this->conflict($e);
        }

        return $this->json(TaskTypeView::fromTaskType($taskType));
    }

    /**
     * What a deletion with reassignment affects (to warn the user that every task will be
     * moved): {"taskCount", "teams": [{"id", "name", "archived", "associated", "taskCount"}]},
     * teams being every team associated with the type or having tasks of it (archived ones
     * included), ordered by name then id.
     */
    #[Route('/{id}/deletion-impact', name: 'api_task_type_deletion_impact', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function deletionImpact(int $id): JsonResponse
    {
        $taskType = $this->taskTypes->find($id);
        if (null === $taskType) {
            return $this->notFound();
        }

        return $this->json(TaskTypeDeletionImpactView::fromImpact($this->globalDeletion->impact($taskType)));
    }

    /**
     * 204 soft delete. Body {"confirmed": true, ...} (App\Dto\TaskTypeDeletionRequest): 422
     * {"error"} without the boolean "confirmed": true, checked after the business refusals
     * below, before any write. Without replacement: 409 {"error"} while used by a task, archived ones included ("reassign");
     * otherwise the type is implicitly dissociated from every team (TASK 169). With
     * {"replacementTaskTypeId": int} (App\Dto\TaskTypeDeletionRequest): every task is moved to
     * the replacement first, which gets associated with the concerned teams
     * (TaskTypeGlobalDeletion); 422 {"error"} for the type itself, an unknown or soft-deleted
     * replacement, or a malformed body.
     */
    #[Route('/{id}', name: 'api_task_type_delete', requirements: ['id' => Requirement::DIGITS], methods: ['DELETE'])]
    public function delete(int $id, #[MapRequestPayload] ?TaskTypeDeletionRequest $payload = null): Response
    {
        $taskType = $this->taskTypes->find($id);
        if (null === $taskType) {
            return $this->notFound();
        }

        if (null !== $payload?->replacementTaskTypeId) {
            return $this->deleteWithReassignment($taskType, $payload->replacementTaskTypeId, true === $payload->confirmed);
        }

        try {
            $this->deletion->delete($taskType, true === $payload?->confirmed);
        } catch (TaskTypeInUseException $e) {
            return $this->conflict($e);
        } catch (ConfirmationRequiredException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    private function deleteWithReassignment(TaskType $taskType, int $replacementId, bool $confirmed): Response
    {
        $replacement = $this->taskTypes->find($replacementId);
        if (null === $replacement) {
            return $this->json(['error' => self::REPLACEMENT_NOT_FOUND], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->globalDeletion->deleteWithReassignment($taskType, $replacement, $confirmed);
        } catch (InvalidReplacementTaskTypeException|ConfirmationRequiredException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (DeletedTaskTypeException) {
            // Deleted concurrently, after the lookup above.
            return $this->notFound();
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    private function conflict(\DomainException $exception): JsonResponse
    {
        return $this->json(['error' => $exception->getMessage()], Response::HTTP_CONFLICT);
    }

    private function notFound(): JsonResponse
    {
        return $this->json(['error' => self::NOT_FOUND], Response::HTTP_NOT_FOUND);
    }
}
