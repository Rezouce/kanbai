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
        private FrozenOccurrenceValues $frozenValues,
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

        $developersById = $this->frozenValues->loadDevelopers(array_map(static fn (ClosedSprintItem $item) => $item->occurrence, $detail->items));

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

            $project = $this->frozenValues->project($occurrence, $frozen);
            $rows[] = new MeetingReportRow(
                id: (int) $occurrence->getId(),
                project: new ReferenceView((int) $project->getId(), $project->getName()),
                title: $this->frozenValues->title($occurrence, $frozen),
                type: ['id' => (int) $type->getId(), 'name' => $type->getName()],
                assignees: array_map(
                    fn (Developer $developer) => $this->developerViews->createSummary($developer),
                    $this->frozenValues->assignees($occurrence, $developersById, $frozen),
                ),
                addedAfterStart: $occurrence->isAddedAfterStart(),
                statusAtStart: $occurrence->isAddedAfterStart() ? 'not_planned' : $occurrence->getStatusAtStart()->value,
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
}
