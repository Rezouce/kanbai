<?php

namespace App\Service\Sprint;

/** Result of SprintCapacityHistory::forTeam(): the last closed sprints, most recent first. */
final readonly class SprintCapacityHistoryResult
{
    /**
     * @param list<SprintCapacityEntry> $entries
     */
    public function __construct(
        public array $entries,
    ) {
    }

    /** Mean capacity of the entries (Not planned excluded), null without entry. */
    public function averageDoneStoryPoints(): ?float
    {
        if ([] === $this->entries) {
            return null;
        }

        return array_sum(array_map(static fn (SprintCapacityEntry $entry): float => $entry->doneStoryPoints, $this->entries)) / \count($this->entries);
    }
}
