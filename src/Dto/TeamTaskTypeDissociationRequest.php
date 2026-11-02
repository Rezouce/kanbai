<?php

namespace App\Dto;

use App\Domain\TaskType\ReassignmentScope;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Optional body of DELETE /api/teams/{teamId}/task-types/{taskTypeId}:
 * {"replacementTaskTypeId": int, "scope": "all"|"unfinished"}, both or neither (422
 * otherwise; an absent body or {} means no reassignment).
 *
 * Strictly typed like TeamTaskTypeRulesRequest (see there): public typed properties rather
 * than a readonly constructor, so that "abc" or an unknown scope is rejected with 422 instead
 * of being coerced. Treat it as immutable.
 */
final class TeamTaskTypeDissociationRequest
{
    #[Assert\When(
        expression: 'this.scope !== null',
        constraints: [new Assert\NotNull(message: 'A replacement task type is required with a scope.')],
    )]
    public ?int $replacementTaskTypeId = null;

    #[Assert\When(
        expression: 'this.replacementTaskTypeId !== null',
        constraints: [new Assert\NotNull(message: 'The reassignment scope ("all" or "unfinished") is required with a replacement task type.')],
    )]
    public ?ReassignmentScope $scope = null;

    public function hasReassignment(): bool
    {
        return null !== $this->replacementTaskTypeId && null !== $this->scope;
    }
}
