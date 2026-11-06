<?php

namespace App\Service\Task;

use App\Entity\Blockage;

/**
 * History of a task: its participations in sprints (sprint chronological order) and all its
 * blockages (blockedAt ASC, then id).
 */
final readonly class TaskHistoryResult
{
    /**
     * @param list<TaskHistoryEntry> $sprints
     * @param list<Blockage>         $blockages
     */
    public function __construct(
        public array $sprints,
        public array $blockages,
        public ?TaskArchiveEntry $archive = null,
    ) {
    }
}
