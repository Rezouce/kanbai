<?php

namespace App\Service\Sprint;

use App\Domain\RichText\PlainTextExtractor;
use App\Domain\Sprint\Exception\SprintNotClosedException;
use App\Domain\Sprint\Exception\SprintNotFoundException;
use App\Domain\Sprint\ParticipationPeriod;
use App\Domain\Sprint\SprintClosingRule;
use App\Dto\TaskFilters;
use App\Dto\TeamView;
use App\Entity\Blockage;
use App\Service\Developer\DeveloperViewFactory;
use App\Service\Task\TaskViewFactory;

/**
 * Data of the HTML meeting view (TASK 058) of a closed sprint, restricted by the task filters:
 * one row per participation, with the relevant comments (the blockages overlapping the
 * participation, the closing comment, the archive comment). Read only; the DoD is never included.
 * Expected status and story points come from the occurrence (computed at the sprint start).
 */
final readonly class MeetingReport
{
    public function __construct(
        private ClosedSprintConsultation $consultation,
        private SprintOccurrenceViewFactory $occurrenceViews,
        private TaskViewFactory $taskViews,
        private DeveloperViewFactory $developerViews,
    ) {
    }

    /**
     * @throws SprintNotFoundException unknown sprint
     * @throws SprintNotClosedException the sprint is still active
     */
    public function get(int $sprintId, TaskFilters $filters = new TaskFilters()): MeetingReportResult
    {
        $detail = $this->consultation->get($sprintId, $filters);
        $sprint = $detail->sprint;
        $end = $sprint->getEndedAt();

        $tasks = array_map(static fn (ClosedSprintItem $item) => $item->occurrence->getTask(), $detail->items);
        $taskViews = $this->taskViews->createMany($tasks);

        $rows = [];
        foreach ($detail->items as $index => $item) {
            $occurrence = $item->occurrence;
            $task = $occurrence->getTask();
            $type = $occurrence->getTypeAtEntry();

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

            $rows[] = new MeetingReportRow(
                id: (int) $occurrence->getId(),
                project: $taskViews[$index]->project,
                title: $task->getTitle(),
                type: ['id' => (int) $type->getId(), 'name' => $type->getName()],
                assignees: $taskViews[$index]->assignees,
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
}
