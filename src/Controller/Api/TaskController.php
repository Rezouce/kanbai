<?php

namespace App\Controller\Api;

use App\Domain\Task\Exception\InvalidStoryPointsException;
use App\Domain\Task\Exception\InvalidTaskProjectException;
use App\Domain\Task\Exception\InvalidTaskTeamException;
use App\Domain\Task\Exception\InvalidTaskTitleException;
use App\Domain\Task\Exception\InvalidTaskTypeException;
use App\Dto\TaskCreationRequest;
use App\Entity\Developer;
use App\Repository\TaskRepository;
use App\Service\Task\TaskCreation;
use App\Service\Task\TaskCreationCommand;
use App\Service\Task\TaskViewFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Tasks (authenticated, see access_control in security.yaml). Any developer may create a
 * task in any active team (membership not required). Logic in App\Service\Task\TaskCreation,
 * JSON built by App\Service\Task\TaskViewFactory (App\Dto\TaskView).
 */
#[Route('/api/tasks', format: 'json')]
final class TaskController extends AbstractController
{
    public function __construct(
        private readonly TaskCreation $creation,
        private readonly TaskRepository $tasks,
        private readonly TaskViewFactory $views,
    ) {
    }

    /**
     * 201 the task. 422: malformed or invalid body (#[MapRequestPayload]), or a domain refusal
     * {"error"} (project missing/ambiguous/unknown/archived, team unknown/archived, type
     * unknown/deleted/not associated with the team); nothing is created.
     */
    #[Route('', name: 'api_task_create', methods: ['POST'])]
    public function create(#[MapRequestPayload] TaskCreationRequest $payload, #[CurrentUser] Developer $developer): JsonResponse
    {
        try {
            $task = $this->creation->create($developer, new TaskCreationCommand(
                title: (string) $payload->title,
                teamId: (int) $payload->teamId,
                typeId: (int) $payload->typeId,
                projectId: $payload->projectId,
                projectName: $payload->projectName,
                description: $payload->description,
                dod: $payload->dod,
                storyPoints: $payload->storyPoints,
            ));
        } catch (InvalidTaskTitleException|InvalidTaskProjectException|InvalidTaskTeamException|InvalidTaskTypeException|InvalidStoryPointsException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($this->views->create($task), Response::HTTP_CREATED);
    }

    /** Archived tasks too. */
    #[Route('/{id}', name: 'api_task_show', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function show(int $id): JsonResponse
    {
        $task = $this->tasks->find($id);
        if (null === $task) {
            return $this->json(['error' => 'Task not found.'], Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->views->create($task));
    }
}
