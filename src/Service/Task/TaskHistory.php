<?php

namespace App\Service\Task;

use App\Domain\Sprint\ParticipationPeriod;
use App\Entity\Blockage;
use App\Entity\Task;
use App\Repository\CommentRepository;
use App\Repository\SprintOccurrenceRepository;

/**
 * History of a task (read only, nothing is written): every sprint it took part in, with the data
 * of each participation, its closing comment and the blockages overlapping it, and all its blockages.
 */
final readonly class TaskHistory
{
    public function __construct(
        private SprintOccurrenceRepository $occurrences,
        private CommentRepository $comments,
    ) {
    }

    public function forTask(Task $task): TaskHistoryResult
    {
        $commentsByOccurrence = [];
        foreach ($this->comments->findByTask($task) as $comment) {
            $occurrenceId = $comment->getSprintOccurrence()?->getId();
            if (null !== $occurrenceId) {
                $commentsByOccurrence[$occurrenceId] = $comment;
            }
        }

        $blockages = $task->getBlockages();
        usort($blockages, static fn (Blockage $a, Blockage $b): int => [$a->getBlockedAt(), $a->getId()] <=> [$b->getBlockedAt(), $b->getId()]);

        $entries = [];
        foreach ($this->occurrences->findByTask($task) as $occurrence) {
            $start = $occurrence->getAddedAt();
            $end = $occurrence->getSprint()->getEndedAt();
            $entries[] = new TaskHistoryEntry(
                $occurrence,
                $commentsByOccurrence[(int) $occurrence->getId()] ?? null,
                array_values(array_filter(
                    $blockages,
                    static fn (Blockage $blockage): bool => ParticipationPeriod::overlapsBlockage($start, $end, $blockage->getBlockedAt(), $blockage->getUnblockedAt()),
                )),
            );
        }

        $archivedAt = $task->getArchivedAt();
        $archive = null === $archivedAt
            ? null
            : new TaskArchiveEntry($task->getArchivedBy(), $archivedAt, $task->getArchiveComment() ?? '');

        return new TaskHistoryResult($entries, $blockages, $archive);
    }
}
