<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/teams/{id}/active-sprint/tasks: {"taskId"}. Strictly typed (public typed
 * property, see SprintTaskSelectionRequest) so that a string is rejected with 422. Treat it as
 * immutable.
 */
final class SprintTaskAdditionRequest
{
    #[Assert\NotNull]
    public ?int $taskId = null;
}
