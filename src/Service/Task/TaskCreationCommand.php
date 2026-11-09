<?php

namespace App\Service\Task;

/**
 * Input of TaskCreation::create(), built with named arguments by the API controller and,
 * later, MCP. Exactly one of $projectId / $projectName must be given; $description and $dod
 * are TipTap JSON documents (null = empty). Checked by TaskCreation, not here.
 */
final readonly class TaskCreationCommand
{
    /**
     * @param array<string, mixed>|null $description
     * @param array<string, mixed>|null                  $dod
     * @param list<array{name: string, content: string}> $files inline files (MCP, TASK 105): original name and raw
     *                                                          bytes, referenced by index from the documents
     */
    public function __construct(
        public string $title,
        public int $teamId,
        public int $typeId,
        public ?int $projectId = null,
        public ?string $projectName = null,
        public ?array $description = null,
        public ?array $dod = null,
        public ?float $storyPoints = null,
        public array $files = [],
    ) {
    }
}
