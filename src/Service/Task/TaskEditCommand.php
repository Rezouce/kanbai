<?php

namespace App\Service\Task;

/**
 * Input of TaskEditing::edit(), built with named arguments by the API controller and, later,
 * MCP. Partial: $title null = unchanged; $description / $dod (TipTap JSON documents) and
 * $storyPoints are applied only when their *Provided flag is true, null then clears the field
 * (an API caller must tell an absent key from null). $projectId / $typeId null = unchanged (a
 * task always has a project and a type: they cannot be cleared). Checked by TaskEditing, not
 * here.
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
        public ?int $projectId = null,
        public ?int $typeId = null,
        public ?int $expectedVersion = null,
    ) {
    }

    /** Changes only the story points (null clears them). */
    public static function storyPoints(?float $storyPoints): self
    {
        return new self(storyPoints: $storyPoints, storyPointsProvided: true);
    }

    /** Moves the task to another (active) project only. */
    public static function project(int $projectId): self
    {
        return new self(projectId: $projectId);
    }

    /** Changes only the type (non-deleted, associated with the task's team). */
    public static function type(int $typeId): self
    {
        return new self(typeId: $typeId);
    }
}
