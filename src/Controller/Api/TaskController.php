<?php

namespace App\Controller\Api;

use App\Domain\RichText\Exception\InvalidRichTextException;
use App\Domain\Task\Exception\ArchivedTaskException;
use App\Domain\Task\Exception\InvalidStoryPointsException;
use App\Domain\Task\Exception\InvalidTaskProjectException;
use App\Domain\Task\Exception\InvalidTaskTeamException;
use App\Domain\Task\Exception\InvalidTaskTitleException;
use App\Domain\Task\Exception\InvalidTaskTypeException;
use App\Domain\Task\Exception\TaskLockedAfterClosingException;
use App\Domain\Task\Exception\TaskLockedInActiveSprintException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Domain\Task\Exception\TaskVersionConflictException;
use App\Dto\TaskCreationRequest;
use App\Dto\TaskUpdateRequest;
use App\Entity\Developer;
use App\Repository\TaskRepository;
use App\Service\Task\TaskCreation;
use App\Service\Task\TaskCreationCommand;
use App\Service\Task\TaskDetailViewFactory;
use App\Service\Task\TaskEditCommand;
use App\Service\Task\TaskEditing;
use App\Service\Task\TaskViewFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Tasks (authenticated, see access_control in security.yaml). Any developer may create a
 * task in any active team (membership not required) and edit any task. Logic in
 * App\Service\Task\TaskCreation / TaskEditing, JSON built by App\Service\Task\TaskViewFactory (App\Dto\TaskView).
 */
#[Route('/api/tasks', format: 'json')]
final class TaskController extends AbstractController
{
    public function __construct(
        private readonly TaskCreation $creation,
        private readonly TaskEditing $editing,
        private readonly TaskRepository $tasks,
        private readonly TaskViewFactory $views,
        private readonly TaskDetailViewFactory $detailViews,
    ) {
    }

    /**
     * 201 the task. 422: malformed or invalid body (#[MapRequestPayload]), or a domain refusal
     * {"error"} (project missing/ambiguous/unknown/archived, team unknown/archived, type
     * unknown/deleted/not associated with the team, invalid description / DoD); nothing is created.
     * The 201 task JSON adds "projectCreated" (TASK 197): true iff this request created the project (new projectName).
     */
    #[Route('', name: 'api_task_create', methods: ['POST'])]
    public function create(#[MapRequestPayload] TaskCreationRequest $payload, #[CurrentUser] Developer $developer): JsonResponse
    {
        try {
            $created = $this->creation->createWithOutcome($developer, new TaskCreationCommand(
                title: (string) $payload->title,
                teamId: (int) $payload->teamId,
                typeId: (int) $payload->typeId,
                projectId: $payload->projectId,
                projectName: $payload->projectName,
                description: $payload->description,
                dod: $payload->dod,
                storyPoints: $payload->storyPoints,
            ));
        } catch (InvalidTaskTitleException|InvalidTaskProjectException|InvalidTaskTeamException|InvalidTaskTypeException|InvalidStoryPointsException|InvalidRichTextException $e) {
            return $this->json(['error' => $e->getMessage(), 'field' => match (true) {
                $e instanceof InvalidTaskTitleException => 'title',
                $e instanceof InvalidTaskProjectException => 'project',
                $e instanceof InvalidTaskTeamException => 'team',
                $e instanceof InvalidTaskTypeException => 'type',
                $e instanceof InvalidStoryPointsException => 'storyPoints',
                default => null,
            }], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // TASK 197: "projectCreated" is part of the creation answer only (not of the task JSON elsewhere).
        return $this->json([...get_object_vars($this->views->create($created->task)), 'projectCreated' => $created->projectCreated], Response::HTTP_CREATED);
    }

    /**
     * 200 the task JSON plus "approvals", "comments", "attachments", "blockages" and "actions" (TaskDetailViewFactory); archived tasks too. 404 {"error", "code": "task_not_found"}.
     */
    #[Route('/{id}', name: 'api_task_show', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function show(int $id, #[CurrentUser] Developer $developer): JsonResponse
    {
        $task = $this->tasks->find($id);
        if (null === $task) {
            return $this->json(['error' => 'Task not found.', 'code' => TaskNotFoundException::CODE], Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->detailViews->create($task, $developer));
    }

    /**
     * 200 the task. Absent key = unchanged; "description" / "dod" / "storyPoints": null clears the
     * field; "projectId" / "typeId" (null = unchanged) keep the approvals, a content change may
     * reset them (TaskEditing). 422: malformed or invalid body (#[MapRequestPayload]: e.g.
     * negative or non-number story points), invalid title, rich text or non-finite story
     * points, unknown/archived project (also when it disappears or is archived during the request), unknown/deleted/not associated type {"error"}; 404 {"error", "code"}: task deleted during the request; 409
     * {"error"}: task in an active sprint (locked); {"error", "code": "task_archived"}: archived task (actual change); nothing is changed.
     */
    #[Route('/{id}', name: 'api_task_update', requirements: ['id' => Requirement::DIGITS], methods: ['PATCH'])]
    public function update(int $id, #[MapRequestPayload] TaskUpdateRequest $payload, Request $request, #[CurrentUser] Developer $developer): JsonResponse
    {
        $task = $this->tasks->find($id);
        if (null === $task) {
            return $this->json(['error' => 'Task not found.'], Response::HTTP_NOT_FOUND);
        }

        // The DTO cannot tell an absent "description" / "dod" / "storyPoints" from null.
        $body = $request->getPayload();

        try {
            $this->editing->edit($task, $developer, new TaskEditCommand(
                title: $payload->title,
                description: $payload->description,
                descriptionProvided: $body->has('description'),
                dod: $payload->dod,
                dodProvided: $body->has('dod'),
                storyPoints: $payload->storyPoints,
                storyPointsProvided: $body->has('storyPoints'),
                projectId: $payload->projectId,
                typeId: $payload->typeId,
                expectedVersion: $payload->version,
            ));
        } catch (InvalidTaskTitleException|InvalidStoryPointsException|InvalidRichTextException|InvalidTaskProjectException|InvalidTaskTypeException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (TaskLockedAfterClosingException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => TaskLockedAfterClosingException::CODE], Response::HTTP_CONFLICT);
        } catch (TaskVersionConflictException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => TaskVersionConflictException::CODE], Response::HTTP_CONFLICT);
        } catch (ArchivedTaskException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => ArchivedTaskException::CODE], Response::HTTP_CONFLICT);
        } catch (TaskLockedInActiveSprintException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => TaskLockedInActiveSprintException::CODE], Response::HTTP_CONFLICT);
        } catch (TaskNotFoundException) {
            // Deleted since it was read above.
            return $this->json(['error' => 'Task not found.', 'code' => TaskNotFoundException::CODE], Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->views->create($task));
    }
}
