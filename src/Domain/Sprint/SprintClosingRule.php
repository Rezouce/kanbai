<?php

namespace App\Domain\Sprint;

use App\Domain\RichText\PlainTextDocument;
use App\Domain\Task\StoryPoints;

/**
 * Rule of the values entered for a task at the sprint closing, the single place enforcing them.
 * Done story points: required for every task, finite and >= 0 (0 allowed). Remaining story
 * points: strictly positive and finite when the task is not Done, empty or 0 when it is Done.
 * Neither value is bounded by the initial total (not known by the rule). A modification of the
 * story points requires a comment (TASK 053, 123): revised total different from the initial total,
 * or, when the planned story points are known, done different from them or remaining different
 * from max(0, initial total - planned). Values are compared with a tolerance
 * (StoryPoints::equals(), TASK 178), not by identity, so that 0.1 done + 0.2 remaining for an initial
 * total of 0.3 is not a modification. A task without initial story points has an initial total of 0:
 * any non-zero revised total is a modification and requires a comment (TASK 178). A task added
 * during the sprint (no planned story points) never requires the comment: a gap is expected there.
 */
final class SprintClosingRule
{
    private function __construct()
    {
    }

    /**
     * @param bool $done whether the current status of the task is Done
     *
     * @return list<SprintClosingViolation> [] when the entry is valid; the done violation (if
     *                                      any) first, then the remaining one (if any)
     */
    public static function check(bool $done, ?float $doneStoryPoints, ?float $remainingStoryPoints): array
    {
        $violations = [];

        if (null === $doneStoryPoints) {
            $violations[] = SprintClosingViolation::DoneStoryPointsRequired;
        } elseif (!is_finite($doneStoryPoints) || $doneStoryPoints < 0) {
            $violations[] = SprintClosingViolation::InvalidDoneStoryPoints;
        }

        if ($done) {
            if (null !== $remainingStoryPoints && 0.0 !== $remainingStoryPoints) {
                $violations[] = SprintClosingViolation::RemainingStoryPointsNotZero;
            }
        } elseif (null === $remainingStoryPoints) {
            $violations[] = SprintClosingViolation::RemainingStoryPointsRequired;
        } elseif (!is_finite($remainingStoryPoints) || $remainingStoryPoints <= 0) {
            $violations[] = SprintClosingViolation::RemainingStoryPointsNotPositive;
        }

        return $violations;
    }

    /**
     * Whether the revised total (revisedTotal()) differs from the initial total of the occurrence
     * (an empty initial total counts 0, so a non-zero revised total is a modification), with the
     * tolerance of StoryPoints::equals(). An empty done value is never a modification: the entry is
     * refused anyway.
     */
    public static function storyPointsModified(?float $initialTotal, ?float $doneStoryPoints, ?float $remainingStoryPoints, ?float $plannedStoryPoints = null): bool
    {
        $revised = self::revisedTotal($doneStoryPoints, $remainingStoryPoints);
        if (null === $revised) {
            return false;
        }
        $initial = $initialTotal ?? 0.0;
        if (!StoryPoints::equals($revised, $initial)) {
            return true;
        }
        if (null === $plannedStoryPoints) {
            return false;
        }

        // Total unchanged: a move between done and remaining is a modification too (TASK 123).
        return !StoryPoints::equals($doneStoryPoints, $plannedStoryPoints)
            || !StoryPoints::equals($remainingStoryPoints ?? 0.0, max(0.0, $initial - $plannedStoryPoints));
    }

    /**
     * A modification of the story points needs a comment (null or blank = none), except for a task
     * without planned story points ($withoutPlannedStoryPoints: added during the sprint, or in the
     * sprint from its start without planned story points): there was no commitment to compare
     * with, a gap with its initial total is expected there, so the comment is optional.
     */
    public static function commentRequired(?float $initialTotal, ?float $doneStoryPoints, ?float $remainingStoryPoints, ?string $comment, ?float $plannedStoryPoints = null, bool $withoutPlannedStoryPoints = false): bool
    {
        return !$withoutPlannedStoryPoints
            && self::storyPointsModified($initialTotal, $doneStoryPoints, $remainingStoryPoints, $plannedStoryPoints)
            && PlainTextDocument::isBlank($comment);
    }

    /** Done + remaining (an empty remaining counts 0); null when the done value is empty. */
    public static function revisedTotal(?float $doneStoryPoints, ?float $remainingStoryPoints): ?float
    {
        return null === $doneStoryPoints ? null : $doneStoryPoints + ($remainingStoryPoints ?? 0.0);
    }
}
