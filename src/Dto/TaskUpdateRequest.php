<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PATCH /api/tasks/{id}: {"title"?, "description"?, "dod"?, "storyPoints"?,
 * "projectId"?, "typeId"?}. Any other field is not mapped, hence ignored. A null description /
 * dod / storyPoints cannot be told apart from an absent one here: the controller checks
 * whether the key is present in the payload (null clears it). The rules (title trimmed
 * 1..255, rich text documents, story points, active project, type associated with the team,
 * active sprint lock) are checked by App\Service\Task\TaskEditing; a negative storyPoints is
 * already refused here (422 with the validation violations, like at creation).
 *
 * Strictly typed like TaskCreationRequest (see there): public typed properties rather than a
 * readonly constructor, so that an HTML string as description or "3" as story points is
 * rejected with 422 instead of being coerced (an integer is accepted as story points; a string
 * projectId / typeId is a 422 too). projectId / typeId null = unchanged. Treat it as immutable.
 */
final class TaskUpdateRequest
{
    public ?string $title = null;

    /** @var array<string, mixed>|null TipTap JSON document, null = empty */
    public ?array $description = null;

    /** @var array<string, mixed>|null TipTap JSON document, null = empty */
    public ?array $dod = null;

    #[Assert\PositiveOrZero]
    public ?float $storyPoints = null;

    public ?int $projectId = null;

    public ?int $typeId = null;

    /** Version of the task the client read (TASK 136); null = no check, the last write wins. */
    public ?int $version = null;
}
