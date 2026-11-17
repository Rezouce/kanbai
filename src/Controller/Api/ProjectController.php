<?php

namespace App\Controller\Api;

use App\Domain\Project\Exception\ProjectHasTasksException;
use App\Domain\Project\Exception\ProjectNameAlreadyUsedException;
use App\Dto\ProjectCreationRequest;
use App\Dto\ProjectListQuery;
use App\Dto\ProjectUpdateRequest;
use App\Dto\ProjectView;
use App\Service\Project\ProjectManagement;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Projects (authenticated, see access_control in security.yaml). Any developer may manage
 * any project. Logic in App\Service\Project\ProjectManagement.
 */
#[Route('/api/projects', format: 'json')]
final class ProjectController extends AbstractController
{
    private const string NOT_FOUND = 'Project not found.';

    public function __construct(private readonly ProjectManagement $projects)
    {
    }

    /**
     * Active projects ordered by name (?includeArchived=1: all projects). A non-blank ?q=
     * is the autocomplete for new tasks: active projects, at most SEARCH_LIMIT; with
     * ?includeArchived=1 the matching archived projects too (flagged `archived`).
     */
    #[Route('', name: 'api_project_list', methods: ['GET'])]
    public function list(#[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)] ProjectListQuery $query = new ProjectListQuery()): JsonResponse
    {
        $projects = '' !== trim($query->q)
            ? $this->projects->search($query->q, $query->includeArchived)
            : $this->projects->list($query->includeArchived);

        return $this->json(array_map(ProjectView::fromProject(...), $projects));
    }

    #[Route('/{id}', name: 'api_project_show', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function show(int $id): JsonResponse
    {
        $project = $this->projects->find($id);
        if (null === $project) {
            return $this->notFound();
        }

        return $this->json(ProjectView::fromProject($project));
    }

    #[Route('', name: 'api_project_create', methods: ['POST'])]
    public function create(#[MapRequestPayload] ProjectCreationRequest $request): JsonResponse
    {
        try {
            $project = $this->projects->create($request->name, $request->url);
        } catch (ValidationFailedException $e) {
            return $this->json($e->getViolations(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (ProjectNameAlreadyUsedException $e) {
            return $this->conflict($e);
        }

        return $this->json(ProjectView::fromProject($project), Response::HTTP_CREATED);
    }

    /**
     * Absent field = unchanged; "url": null or "" clears the URL. Atomic: 422/409 change nothing.
     */
    #[Route('/{id}', name: 'api_project_update', requirements: ['id' => Requirement::DIGITS], methods: ['PATCH'])]
    public function update(int $id, #[MapRequestPayload] ProjectUpdateRequest $payload, Request $request): JsonResponse
    {
        $project = $this->projects->find($id);
        if (null === $project) {
            return $this->notFound();
        }

        // The DTO cannot tell an absent "url" from "url": null.
        $changeUrl = $request->getPayload()->has('url');

        try {
            $this->projects->update($project, $payload->name, $changeUrl, $payload->url);
        } catch (ValidationFailedException $e) {
            return $this->json($e->getViolations(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (ProjectNameAlreadyUsedException $e) {
            return $this->conflict($e);
        }

        return $this->json(ProjectView::fromProject($project));
    }

    /**
     * 204 when no task (archived ones included) references the project; 409 {"error"} otherwise.
     */
    #[Route('/{id}', name: 'api_project_delete', requirements: ['id' => Requirement::DIGITS], methods: ['DELETE'])]
    public function delete(int $id): Response
    {
        $project = $this->projects->find($id);
        if (null === $project) {
            return $this->notFound();
        }

        try {
            $this->projects->delete($project);
        } catch (ProjectHasTasksException $e) {
            return $this->conflict($e);
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    /**
     * Logical archiving, with or without tasks (idempotent).
     */
    #[Route('/{id}/archive', name: 'api_project_archive', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function archive(int $id): JsonResponse
    {
        $project = $this->projects->find($id);
        if (null === $project) {
            return $this->notFound();
        }

        $this->projects->archive($project);

        return $this->json(ProjectView::fromProject($project));
    }

    #[Route('/{id}/reactivate', name: 'api_project_reactivate', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function reactivate(int $id): JsonResponse
    {
        $project = $this->projects->find($id);
        if (null === $project) {
            return $this->notFound();
        }

        $this->projects->reactivate($project);

        return $this->json(ProjectView::fromProject($project));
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
