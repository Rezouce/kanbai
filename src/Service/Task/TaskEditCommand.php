<?php

namespace App\Service\Task;

/**
 * Input of TaskEditing::edit(), built with named arguments by the API controller and, later,
 * MCP. Partial: $title null = unchanged; $description / $dod (TipTap JSON documents) and
 * $storyPoints are applied only when their *Provided flag is true, null then clears the field
 * (an API caller must tell an absent key from null). Checked by TaskEditing, not here.
 */
final readonly class TaskEditCommand
{
    /**
     * @param array<string, mixed>|null $description
     * @param array<string, mixed>|null $dod
     */
    public function __construct(
        public ?string $title = null,
        public ?array $description = null,
        public bool $descriptionProvided = false,
        public ?array $dod = null,
        public bool $dodProvided = false,
        public ?float $storyPoints = null,
        public bool $storyPointsProvided = false,
    ) {
    }

    /** Changes only the story points (null clears them). */
    public static function storyPoints(?float $storyPoints): self
    {
        return new self(storyPoints: $storyPoints, storyPointsProvided: true);
    }
}
