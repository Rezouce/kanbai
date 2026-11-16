<?php

namespace App\Service\Sprint;

use App\Domain\RichText\PlainTextExtractor;
use App\Domain\Sprint\Exception\SprintNotFoundException;
use App\Domain\Sprint\ParticipationPeriod;
use App\Domain\Sprint\SprintClosingRule;
use App\Dto\ReferenceView;
use App\Dto\TaskFilters;
use App\Dto\TeamView;
use App\Entity\Blockage;
use App\Entity\Developer;
use App\Entity\SprintOccurrence;
use App\Repository\DeveloperRepository;
use App\Service\Developer\DeveloperViewFactory;

/**
 * Data of the HTML meeting view (TASK 058) of a sprint, closed or active (TASK 156), restricted by
 * the task filters: one row per participation, with the relevant comments (the blockages
 * overlapping the participation, the closing comment, the archive comment). Read only; the DoD is
 * never included. Expected status and story points come from the occurrence (computed at the sprint
 * start).
 *
 * Closed sprint: project, title and assignees (in order) are the ones frozen at the closing, stored
 * on the occurrence (the current value of the task for an occurrence without frozen value).
 * Active sprint: they are the current ones of the task; "endedAt", the status at the end and the
 * done / revised remaining / revised total story points are null, and there is no closing comment.
 */
final readonly class MeetingReport
{
    public function __construct(
        private ClosedSprintConsultation $consultation,
        private SprintOccurrenceViewFactory $occurrenceViews,
        private DeveloperRepository $developers,
        private DeveloperViewFactory $developerViews,
    ) {
    }

    /**
     * @throws SprintNotFoundException unknown sprint
     */
    public function get(int $sprintId, TaskFilters $filters = new TaskFilters()): MeetingReportResult
    {
        $detail = $this->consultation->getClosedOrActive($sprintId, $filters);
        $sprint = $detail->sprint;
        $end = $sprint->getEndedAt();

        $developersById = $this->frozenAssignees($detail->items);

        $rows = [];
        foreach ($detail->items as $item) {
            $occurrence = $item->occurrence;
            $task = $occurrence->getTask();
            $type = $occurrence->getTypeAtEntry();
            $frozen = null !== $end;

            // A planned task takes part from the sprint start, an added one from its addition.
            $participationStart = $occurrence->isAddedAfterStart() ? $occurrence->getAddedAt() : $sprint->getStartedAt();
            $blockages = $task->getBlockages();
            usort($blockages, static fn (Blockage $a, Blockage $b): int => [$a->getBlockedAt(), $a->getId()] <=> [$b->getBlockedAt(), $b->getId()]);

            $comments = [];
            foreach ($blockages as $blockage) {
                if (ParticipationPeriod::overlapsBlockage($participationStart, $end, $blockage->getBlockedAt(), $blockage->getUnblockedAt())) {
                    $comments[] = new MeetingReportComment(
                        'blockage',
                        $blockage->getComment(),
                        $this->developerViews->createSummary($blockage->getBlockedBy()),
                        SprintOccurrenceViewFactory::formatDate($blockage->getBlockedAt()),
                    );
                }
            }
            if (null !== $item->closingComment) {
                $comments[] = new MeetingReportComment(
                    'closing',
                    PlainTextExtractor::fromDocument($item->closingComment->getContent()),
                    $this->developerViews->createSummary($item->closingComment->getAuthor()),
                    SprintOccurrenceViewFactory::formatDate($item->closingComment->getCreatedAt()),
                );
            }
            $archive = $this->occurrenceViews->archive($task);
            if (null !== $archive) {
                $comments[] = new MeetingReportComment(
                    'archive',
                    (string) $archive['comment'],
                    $archive['archivedBy'],
                    $archive['archivedAt'],
                );
            }

            $project = $frozen ? ($occurrence->getProjectAtClosing() ?? $task->getProject()) : $task->getProject();
            $rows[] = new MeetingReportRow(
                id: (int) $occurrence->getId(),
                project: new ReferenceView((int) $project->getId(), $project->getName()),
                title: ($frozen ? $occurrence->getTitleAtClosing() : null) ?? $task->getTitle(),
                type: ['id' => (int) $type->getId(), 'name' => $type->getName()],
                assignees: array_map(
                    fn (Developer $developer) => $this->developerViews->createSummary($developer),
                    $this->assigneesOf($occurrence, $frozen, $developersById),
                ),
                addedAfterStart: $occurrence->isAddedAfterStart(),
                statusAtStart: $occurrence->isAddedAfterStart() ? 'not_planned' : $occurrence->getStatusAtStart()?->value,
                statusAtEnd: $occurrence->getStatusAtEnd()?->value,
                expectedStatus: $occurrence->getExpectedStatus()->value,
                storyPoints: new MeetingReportStoryPoints(
                    $occurrence->getPlannedStoryPoints(),
                    $occurrence->getInitialTotalStoryPoints(),
                    $occurrence->getDoneStoryPoints(),
                    $occurrence->getRevisedRemainingStoryPoints(),
                    SprintClosingRule::revisedTotal($occurrence->getDoneStoryPoints(), $occurrence->getRevisedRemainingStoryPoints()),
                ),
                comments: $comments,
            );
        }

        return new MeetingReportResult([
            'id' => $sprint->getId(),
            'number' => $sprint->getNumber(),
            'name' => $sprint->getName(),
            'team' => TeamView::fromTeam($sprint->getTeam()),
            'startedAt' => SprintOccurrenceViewFactory::formatDate($sprint->getStartedAt()),
            'endedAt' => SprintOccurrenceViewFactory::formatDate($end),
        ], $rows);
    }

    /**
     * Developers referenced by the frozen assignees of the items, in one query, by id.
     *
     * @param list<ClosedSprintItem> $items
     *
     * @return array<int, Developer>
     */
    private function frozenAssignees(array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            foreach ($item->occurrence->getAssigneeIdsAtClosing() ?? [] as $id) {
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
     * @param array<int, Developer> $developersById
     *
     * @return list<Developer>
     */
    private function assigneesOf(SprintOccurrence $occurrence, bool $frozen, array $developersById): array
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
