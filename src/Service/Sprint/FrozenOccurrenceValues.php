<?php

namespace App\Service\Sprint;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\SprintOccurrence;
use App\Repository\DeveloperRepository;

/**
 * Title, project and assignees of a sprint occurrence as frozen when the sprint was closed (TASK 156),
 * with the current value of the task for an occurrence without frozen value. Shared by the meeting
 * report and the closed sprint consultation (TASK 193). For an active sprint ($frozen false), the
 * values are the current ones of the task.
 */
final readonly class FrozenOccurrenceValues
{
    public function __construct(
        private DeveloperRepository $developers,
    ) {
    }

    public function title(SprintOccurrence $occurrence, bool $frozen = true): string
    {
        return ($frozen ? $occurrence->getTitleAtClosing() : null) ?? $occurrence->getTask()->getTitle();
    }

    public function project(SprintOccurrence $occurrence, bool $frozen = true): Project
    {
        return ($frozen ? $occurrence->getProjectAtClosing() : null) ?? $occurrence->getTask()->getProject();
    }

    /**
     * Developers referenced by the frozen assignees of the occurrences, in one query, by id.
     *
     * @param iterable<SprintOccurrence> $occurrences
     *
     * @return array<int, Developer>
     */
    public function loadDevelopers(iterable $occurrences): array
    {
        $ids = [];
        foreach ($occurrences as $occurrence) {
            foreach ($occurrence->getAssigneeIdsAtClosing() ?? [] as $id) {
                $ids[$id] = $id;
            }
        }
        if ([] === $ids) {
            return [];
        }

        $byId = [];
        foreach ($this->developers->findBy(['id' => array_values($ids)]) as $developer) {
            $byId[(int) $developer->getId()] = $developer;
        }

        return $byId;
    }

    /**
     * @param array<int, Developer> $developersById see loadDevelopers()
     *
     * @return list<Developer>
     */
    public function assignees(SprintOccurrence $occurrence, array $developersById, bool $frozen = true): array
    {
        $ids = $frozen ? $occurrence->getAssigneeIdsAtClosing() : null;
        if (null === $ids) {
            return $occurrence->getTask()->getAssignees();
        }

        $assignees = [];
        foreach ($ids as $id) {
            if (isset($developersById[$id])) {
                $assignees[] = $developersById[$id];
            }
        }

        return $assignees;
    }
}
