<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/tasks: {"title", "teamId", "typeId", "projectId"?, "projectName"?,
 * "description"?, "dod"?, "storyPoints"?}. Any other field (status, creator, position...) is
 * not mapped, hence ignored. The domain rules (exactly one of projectId / projectName, active
 * team and project, type associated with the team) are checked by App\Service\Task\TaskCreation.
 *
 * Strictly typed like TeamTaskTypeRulesRequest (see there): public typed properties rather
 * than a readonly constructor, so that "3" as story points or "core" as team id is rejected
 * with 422 instead of being coerced (an integer is accepted as story points). Treat it as
 * immutable.
 */
final class TaskCreationRequest
{
    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Length(max: 255, normalizer: 'trim')]
    public ?string $title = null;

    #[Assert\NotNull]
    public ?int $teamId = null;

    #[Assert\NotNull]
    public ?int $typeId = null;

    public ?int $projectId = null;

    public ?string $projectName = null;

    /** @var array<string, mixed>|null TipTap JSON document, null = empty */
    public ?array $description = null;

    /** @var array<string, mixed>|null TipTap JSON document, null = empty */
    public ?array $dod = null;

    #[Assert\PositiveOrZero]
    public ?float $storyPoints = null;
}
