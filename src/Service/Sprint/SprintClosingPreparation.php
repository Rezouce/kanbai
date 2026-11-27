<?php

namespace App\Service\Sprint;

use App\Domain\RichText\PlainTextDocument;
use App\Domain\Sprint\Exception\InvalidSprintClosingTaskException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\NoActiveSprintException;
use App\Domain\Sprint\SprintClosingRule;
use App\Domain\Sprint\SprintClosingViolation;
use App\Domain\Task\TaskStatus;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Repository\SprintOccurrenceRepository;
use App\Repository\SprintRepository;
use App\Repository\TaskRepository;
use App\Repository\TeamRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Preparation of the closing of the active sprint of a team (TASK 052), reused by the API, the
 * closing itself (TASK 053/054) and the MCP: the tasks of the sprint, and the check of the values
 * entered for each of them with App\Domain\Sprint\SprintClosingRule (a modification of the story
 * points requires a comment, plain text, TASK 053).
 *
 * validate() runs inside the caller's transaction and locks, in this order, the team row
 * (TeamRepository::lockByIds()) then the task rows of the sprint (FOR UPDATE); the status of the
 * tasks (Done or not) is read at that moment. Nothing is written.
 */
final readonly class SprintClosingPreparation
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TeamRepository $teams,
        private TaskRepository $tasks,
        private SprintRepository $sprints,
        private SprintOccurrenceRepository $occurrences,
    ) {
    }

    /**
     * @throws InvalidSprintTeamException unknown team
     * @throws NoActiveSprintException    the team has no active sprint
     */
    public function prepare(int $teamId): SprintClosingPreparationResult
    {
        $sprint = $this->activeSprint($teamId);

        return new SprintClosingPreparationResult($sprint, $this->occurrences->findBySprint($sprint));
    }

    /**
     * @param array<int, array{done: ?float, remaining: ?float, comment?: ?string}> $entriesByTaskId the values
     *                                                                                               entered (task id => values, null = empty, comment: plain text); a task of the
     *                                                                                               sprint without entry counts as both values empty and no comment
     *
     * @throws \LogicException                   outside a transaction
     * @throws InvalidSprintTeamException        unknown team
     * @throws NoActiveSprintException           the team has no active sprint
     * @throws InvalidSprintClosingTaskException an entry for a task not in the active sprint
     */
    public function validate(int $teamId, array $entriesByTaskId): SprintClosingValidationResult
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('The sprint closing validation must run inside a transaction.');
        }

        $this->teams->lockByIds([$teamId]);
        $sprint = $this->activeSprint($teamId);
        $occurrences = $this->occurrences->findBySprint($sprint);

        $taskIds = array_map(static fn (SprintOccurrence $occurrence): int => (int) $occurrence->getTask()->getId(), $occurrences);
        foreach (array_keys($entriesByTaskId) as $taskId) {
            if (!\in_array($taskId, $taskIds, true)) {
                throw InvalidSprintClosingTaskException::notInActiveSprint($taskId);
            }
        }

        // Current status of the tasks, read under lock.
        $done = [];
        foreach ($this->tasks->lockByIds($taskIds) as $task) {
            $done[(int) $task->getId()] = TaskStatus::Done === $task->getStatus();
        }

        $items = [];
        foreach ($occurrences as $occurrence) {
            $taskId = (int) $occurrence->getTask()->getId();
            $doneStoryPoints = $entriesByTaskId[$taskId]['done'] ?? null;
            $remainingStoryPoints = $entriesByTaskId[$taskId]['remaining'] ?? null;
            $comment = self::normalizedComment($entriesByTaskId[$taskId]['comment'] ?? null);
            $initialTotal = $occurrence->getInitialTotalStoryPoints();
            $planned = $occurrence->getPlannedStoryPoints();

            $violations = SprintClosingRule::check($done[$taskId] ?? false, $doneStoryPoints, $remainingStoryPoints);
            if (SprintClosingRule::commentRequired($initialTotal, $doneStoryPoints, $remainingStoryPoints, $comment, $planned, $occurrence->isAddedAfterStart() || null === $planned)) {
                $violations[] = SprintClosingViolation::CommentRequired;
            }

            $items[] = new SprintClosingValidationItem(
                $occurrence,
                $doneStoryPoints,
                $remainingStoryPoints,
                SprintClosingRule::revisedTotal($doneStoryPoints, $remainingStoryPoints),
                $violations,
                SprintClosingRule::storyPointsModified($initialTotal, $doneStoryPoints, $remainingStoryPoints, $planned),
                $comment,
            );
        }

        return new SprintClosingValidationResult($sprint, $items);
    }

    /** The comment trimmed, null when empty or blank. */
    private static function normalizedComment(?string $comment): ?string
    {
        if (null === $comment) {
            return null;
        }
        $trimmed = trim($comment);

        return PlainTextDocument::isBlank($trimmed) ? null : $trimmed;
    }

    private function activeSprint(int $teamId): Sprint
    {
        $team = $this->teams->find($teamId);
        if (null === $team) {
            throw InvalidSprintTeamException::notFound($teamId);
        }

        return $this->sprints->findActiveForTeam($team) ?? throw NoActiveSprintException::forTeam($team->getName());
    }
}
