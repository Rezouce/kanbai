<?php

namespace App\Controller\Api;

use App\Domain\TaskType\Exception\ArchivedTeamException;
use App\Domain\TaskType\Exception\DeletedTaskTypeException;
use App\Domain\TaskType\Exception\InvalidReplacementTaskTypeException;
use App\Domain\TaskType\Exception\InvalidRequiredApprovalsException;
use App\Domain\TaskType\Exception\NotTeamMemberException;
use App\Domain\TaskType\Exception\TaskTypeNotAssociatedException;
use App\Domain\TaskType\Exception\TaskTypeStillUsedByTeamTasksException;
use App\Dto\TeamTaskTypeDissociationRequest;
use App\Dto\TeamTaskTypeRulesRequest;
use App\Dto\TeamTaskTypeView;
use App\Entity\Developer;
use App\Repository\TeamRepository;
use App\Service\TaskType\TaskTypeManagement;
use App\Service\TaskType\TeamTaskTypeAssociation;
use App\Service\TaskType\TeamTaskTypeRules;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Task types of a team (authenticated, see access_control in security.yaml). Any developer
 * may read them and edit the rules of an association; only members of the team may
 * associate or dissociate. Logic in App\Service\TaskType\TeamTaskTypeAssociation and
 * App\Service\TaskType\TeamTaskTypeRules. JSON: App\Dto\TeamTaskTypeView.
 * Unknown team, unknown or soft-deleted type: 404 {"error"}.
 */
#[Route('/api/teams/{teamId}/task-types', requirements: ['teamId' => Requirement::DIGITS], format: 'json')]
final class TeamTaskTypeController extends AbstractController
{
    private const string TEAM_NOT_FOUND = 'Team not found.';
    private const string TASK_TYPE_NOT_FOUND = 'Task type not found.';
    private const string REPLACEMENT_NOT_FOUND = 'Replacement task type not found.';

    public function __construct(
        private readonly TeamTaskTypeAssociation $association,
        private readonly TeamRepository $teams,
        private readonly TaskTypeManagement $taskTypes,
        private readonly TeamTaskTypeRules $rules,
    ) {
    }

    /** Associations ordered by type name, soft-deleted types excluded; archived teams too. */
    #[Route('', name: 'api_team_task_type_list', methods: ['GET'])]
    public function list(int $teamId): JsonResponse
    {
        $team = $this->teams->find($teamId);
        if (null === $team) {
            return $this->error(self::TEAM_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }

        return $this->json(array_map(TeamTaskTypeView::fromAssociation(...), $this->association->list($team)));
    }

    /**
     * 201 new association (default rules), 200 when it already existed (rules unchanged).
     * 403 non-member, 409 archived team.
     */
    #[Route('/{taskTypeId}', name: 'api_team_task_type_associate', requirements: ['taskTypeId' => Requirement::DIGITS], methods: ['PUT'])]
    public function associate(int $teamId, int $taskTypeId, #[CurrentUser] Developer $developer): JsonResponse
    {
        $team = $this->teams->find($teamId);
        if (null === $team) {
            return $this->error(self::TEAM_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }
        $taskType = $this->taskTypes->find($taskTypeId);
        if (null === $taskType) {
            return $this->error(self::TASK_TYPE_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }

        try {
            [$association, $created] = $this->association->associateReportingCreation($team, $taskType, $developer);
        } catch (NotTeamMemberException $e) {
            return $this->error($e->getMessage(), Response::HTTP_FORBIDDEN);
        } catch (ArchivedTeamException $e) {
            return $this->error($e->getMessage(), Response::HTTP_CONFLICT);
        } catch (DeletedTaskTypeException) {
            // Deleted concurrently, after the lookup above.
            return $this->error(self::TASK_TYPE_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }

        return $this->json(TeamTaskTypeView::fromAssociation($association), $created ?Response::HTTP_CREATED : Response::HTTP_OK);
    }

    /**
     * Partial update of the rules of the association (absent field: unchanged), any
     * developer, archived teams included. 422 invalid rules (negative or non-integer
     * approvals, non-boolean story points: refused by #[MapRequestPayload]), 404 type not
     * associated with the team.
     */
    #[Route('/{taskTypeId}', name: 'api_team_task_type_update_rules', requirements: ['taskTypeId' => Requirement::DIGITS], methods: ['PATCH'])]
    public function updateRules(int $teamId, int $taskTypeId, #[MapRequestPayload] TeamTaskTypeRulesRequest $payload): JsonResponse
    {
        $team = $this->teams->find($teamId);
        if (null === $team) {
            return $this->error(self::TEAM_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }
        $taskType = $this->taskTypes->find($taskTypeId);
        if (null === $taskType) {
            return $this->error(self::TASK_TYPE_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }

        try {
            $association = $this->rules->update($team, $taskType, $payload->requiredApprovals, $payload->storyPointsRequired);
        } catch (TaskTypeNotAssociatedException $e) {
            return $this->error($e->getMessage(), Response::HTTP_NOT_FOUND);
        } catch (InvalidRequiredApprovalsException $e) {
            // Already refused by the DTO validation; kept as a safety net.
            return $this->error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(TeamTaskTypeView::fromAssociation($association));
    }

    /**
     * 204. Optional JSON body
     * {"replacementTaskTypeId", "scope": "all"|"unfinished"} reassigning the tasks of the team
     * using the type first (App\Dto\TeamTaskTypeDissociationRequest). 403 non-member, 404 type
     * not associated with the team (checked after membership), 409
     * while tasks of the team (archived ones included) use the type and no replacement is
     * given, 422 malformed body or invalid replacement (unknown, soft-deleted, not associated
     * with the team, or the type itself).
     */
    #[Route('/{taskTypeId}', name: 'api_team_task_type_dissociate', requirements: ['taskTypeId' => Requirement::DIGITS], methods: ['DELETE'])]
    public function dissociate(
        int $teamId,
        int $taskTypeId,
        #[CurrentUser] Developer $developer,
        #[MapRequestPayload] ?TeamTaskTypeDissociationRequest $payload = null,
    ): Response {
        $team = $this->teams->find($teamId);
        if (null === $team) {
            return $this->error(self::TEAM_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }
        $taskType = $this->taskTypes->find($taskTypeId);
        if (null === $taskType) {
            return $this->error(self::TASK_TYPE_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }

        $replacement = null;
        $scope = null;
        if (null !== $payload && $payload->hasReassignment()) {
            $replacement = $this->taskTypes->find((int) $payload->replacementTaskTypeId);
            $scope = $payload->scope;
        }

        try {
            if ($payload?->hasReassignment() && null === $replacement) {
                // 403 then 404 on the type take precedence over an unknown replacement.
                $this->association->assertDissociable($team, $taskType, $developer);

                return $this->error(self::REPLACEMENT_NOT_FOUND, Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $this->association->dissociate($team, $taskType, $developer, $replacement, $scope);
        } catch (NotTeamMemberException $e) {
            return $this->error($e->getMessage(), Response::HTTP_FORBIDDEN);
        } catch (TaskTypeNotAssociatedException $e) {
            return $this->error($e->getMessage(), Response::HTTP_NOT_FOUND);
        } catch (TaskTypeStillUsedByTeamTasksException $e) {
            return $this->error($e->getMessage(), Response::HTTP_CONFLICT);
        } catch (InvalidReplacementTaskTypeException $e) {
            return $this->error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    private function error(string $message, int $status): JsonResponse
    {
        return $this->json(['error' => $message], $status);
    }
}
