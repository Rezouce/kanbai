<?php

namespace App\Service\Sprint;

use App\Domain\RichText\PlainTextDocument;
use App\Domain\Sprint\Exception\InvalidSprintClosingTaskException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\NoActiveSprintException;
use App\Domain\Sprint\Exception\SprintClosingRefusedException;
use App\Domain\Task\TaskStatus;
use App\Entity\Comment;
use App\Entity\Developer;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Records the values entered at the closing of the active sprint of a team (TASK 053), inside the
 * caller's transaction (the definitive closing of TASK 054 calls it in its own, and ends the
 * sprint itself; this service does not).
 *
 * The entries are validated by SprintClosingPreparation::validate() (same locks, same errors); when
 * refused nothing is written. Otherwise, for each occurrence: SprintOccurrence::recordClosing() with
 * the current status of the task, and a regular App\Entity\Comment (task, author, plain text
 * converted by PlainTextDocument) associated with the occurrence when a comment was given. The
 * start snapshot of the occurrence is never overwritten.
 *
 * Carry-over (TASK 159): the estimated story points of a task that is not Done take the revised
 * remaining value entered at the closing (same transaction). This is not a content modification:
 * approvals are kept (no ApprovalReset), and the frozen values of the occurrence (initial total,
 * planned) are untouched. A Done task keeps its estimate.
 */
final readonly class SprintClosingRecording
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SprintClosingPreparation $preparation,
    ) {
    }

    /**
     * @param array<int, array{done: ?float, remaining: ?float, comment?: ?string}> $entriesByTaskId see SprintClosingPreparation::validate()
     *
     * @throws \LogicException                   outside a transaction
     * @throws InvalidSprintTeamException        unknown team
     * @throws NoActiveSprintException           the team has no active sprint
     * @throws InvalidSprintClosingTaskException an entry for a task not in the active sprint
     * @throws SprintClosingRefusedException     at least one entry is refused
     */
    public function record(int $teamId, array $entriesByTaskId, Developer $author): SprintClosingValidationResult
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('The sprint closing must be recorded inside a transaction.');
        }

        $result = $this->preparation->validate($teamId, $entriesByTaskId);
        if (!$result->canClose()) {
            throw new SprintClosingRefusedException($result);
        }

        $author = $this->managed($author);
        foreach ($result->items as $item) {
            $occurrence = $item->occurrence;
            $task = $occurrence->getTask();
            $status = $task->getStatus();
            $remaining = $item->remainingStoryPoints;
            if (TaskStatus::Done === $status) {
                $remaining ??= 0.0;
            }
            $occurrence->recordClosing($status, (float) $item->doneStoryPoints, $remaining);
            if (TaskStatus::Done !== $status && null !== $item->remainingStoryPoints) {
                // Carry-over (TASK 159): not a content edit, so no ApprovalReset nor TaskEditing.
                $task->setStoryPoints($item->remainingStoryPoints);
            }

            if (null !== $item->comment) {
                $this->entityManager->persist(new Comment($task, $author, PlainTextDocument::fromText($item->comment), $occurrence));
            }
        }
        $this->entityManager->flush();

        return $result;
    }

    /**
     * A detached author (e.g. loaded before an EntityManager::clear()) is replaced by the managed
     * one, so that the new comment does not reference an unknown entity.
     */
    private function managed(Developer $developer): Developer
    {
        if ($this->entityManager->contains($developer)) {
            return $developer;
        }

        return $this->entityManager->find(Developer::class, $developer->getId())
            ?? throw new \InvalidArgumentException(\sprintf('Unknown developer %d.', (int) $developer->getId()));
    }
}
