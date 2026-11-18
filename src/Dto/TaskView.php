<?php

namespace App\Dto;

/**
 * JSON representation of a task (detail), see "Tasks" in docs/architecture.md:
 * {"id", "title", "description", "dod", "project": {"id", "name"}, "team": {"id", "name"},
 *  "type": {"id", "name"}, "storyPoints", "status", "backlogPosition", "blocked",
 *  "readyForWork", "approvalCount", "requiredApprovals", "creator": {"id", "name", "avatar"},
 *  "assignees": [{"id", "name", "avatar"}], "version" (TASK 136), "createdAt", "updatedAt"}.
 *
 * Built by App\Service\Task\TaskViewFactory only (ready-for-work tag, rules and avatar URLs).
 * "approvalCount" is the number of distinct developers who approved, the creator excluded
 * (ReadyForWork::countApprovals(), same rule as "readyForWork").
 */
final readonly class TaskView
{
    /**
     * @param array<string, mixed>|null  $description TipTap JSON document, null = empty
     * @param array<string, mixed>|null  $dod         TipTap JSON document, null = empty
     * @param string                     $status      App\Domain\Task\TaskStatus value
     * @param int|null                   $requiredApprovals rule of the (team, type) association, null when not associated
     * @param list<DeveloperSummaryView> $assignees   ordered by assignment date
     * @param string                     $createdAt   ISO 8601, UTC
     * @param string                     $updatedAt   ISO 8601, UTC
     */
    public function __construct(
        public int $id,
        public string $title,
        public ?array $description,
        public ?array $dod,
        public ReferenceView $project,
        public ReferenceView $team,
        public ReferenceView $type,
        public ?float $storyPoints,
        public string $status,
        public int $backlogPosition,
        public bool $blocked,
        public bool $readyForWork,
        public int $approvalCount,
        public ?int $requiredApprovals,
        public DeveloperSummaryView $creator,
        public array $assignees,
        public int $version,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }
}
