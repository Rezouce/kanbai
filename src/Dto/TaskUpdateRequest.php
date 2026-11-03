<?php

namespace App\Dto;

/**
 * Body of PATCH /api/tasks/{id}: {"title"?, "description"?, "dod"?}. Any other field is not
 * mapped, hence ignored. A null description / dod cannot be told apart from an absent one
 * here: the controller checks whether the key is present in the payload (null clears it).
 * The rules (title trimmed 1..255, rich text documents) are checked by
 * App\Service\Task\TaskEditing.
 *
 * Strictly typed like TaskCreationRequest (see there): public typed properties rather than a
 * readonly constructor, so that an HTML string as description is rejected with 422 instead
 * of being coerced. Treat it as immutable.
 */
final class TaskUpdateRequest
{
    public ?string $title = null;

    /** @var array<string, mixed>|null TipTap JSON document, null = empty */
    public ?array $description = null;

    /** @var array<string, mixed>|null TipTap JSON document, null = empty */
    public ?array $dod = null;
}
