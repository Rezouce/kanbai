<?php

namespace App\Service\Sprint;

use App\Domain\Sprint\SprintClosingRule;
use App\Entity\Developer;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Service\Developer\DeveloperViewFactory;

/**
 * JSON of the participation of a task in a sprint (data of the participation, never the current
 * task) and of the archive data of an archived task; shared by the closed sprint consultation
 * (TASK 055) and the task history (TASK 056). Dates are RFC 3339 with milliseconds, in UTC.
 */
final readonly class SprintOccurrenceViewFactory
{
    public function __construct(
        private DeveloperViewFactory $developerViews,
        private FrozenOccurrenceValues $frozenValues,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function occurrence(SprintOccurrence $occurrence): array
    {
        return [
            'id' => $occurrence->getId(),
            'addedAfterStart' => $occurrence->isAddedAfterStart(),
            'addedAt' => self::formatDate($occurrence->getAddedAt()),
            'statusAtStart' => $occurrence->getStatusAtStart()->value,
            'statusAtEnd' => $occurrence->getStatusAtEnd()?->value,
            'plannedStoryPoints' => $occurrence->getPlannedStoryPoints(),
            'initialTotalStoryPoints' => $occurrence->getInitialTotalStoryPoints(),
            'expectedStatus' => $occurrence->getExpectedStatus()->value,
            'typeAtEntry' => ['id' => $occurrence->getTypeAtEntry()->getId(), 'name' => $occurrence->getTypeAtEntry()->getName()],
            'doneStoryPoints' => $occurrence->getDoneStoryPoints(),
            'revisedRemainingStoryPoints' => $occurrence->getRevisedRemainingStoryPoints(),
            'revisedTotalStoryPoints' => SprintClosingRule::revisedTotal($occurrence->getDoneStoryPoints(), $occurrence->getRevisedRemainingStoryPoints()),
        ];
    }

    /**
     * Title, project and assignees (in order) frozen at the closing of the sprint (TASK 193).
     *
     * @param array<int, Developer> $developersById see FrozenOccurrenceValues::loadDevelopers()
     *
     * @return array{title: string, project: array{id: int, name: string}, assignees: list<array<string, mixed>>}
     */
    public function atClosing(SprintOccurrence $occurrence, array $developersById): array
    {
        $project = $this->frozenValues->project($occurrence);

        return [
            'title' => $this->frozenValues->title($occurrence),
            'project' => ['id' => (int) $project->getId(), 'name' => $project->getName()],
            'assignees' => array_map(
                fn (Developer $developer) => $this->developerViews->createSummary($developer),
                $this->frozenValues->assignees($occurrence, $developersById),
            ),
        ];
    }

    /**
     * @return array<string, mixed>|null null when the task is not archived
     */
    public function archive(Task $task): ?array
    {
        if (!$task->isArchived()) {
            return null;
        }
        $archivedBy = $task->getArchivedBy();

        return [
            'archivedAt' => self::formatDate($task->getArchivedAt()),
            'archivedBy' => null === $archivedBy ? null : $this->developerViews->createSummary($archivedBy),
            'comment' => $task->getArchiveComment(),
        ];
    }

    public static function formatDate(?\DateTimeImmutable $date): ?string
    {
        return $date?->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::RFC3339_EXTENDED);
    }
}
