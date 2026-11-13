<?php

namespace App\Domain\Task;

use App\Domain\Task\Exception\InvalidStoryPointsException;

/**
 * Story points value rules, the single place enforcing them (Task::setStoryPoints(), hence
 * creation, editing and, later, MCP): null (empty) or any finite number >= 0, any precision,
 * no increment imposed, kept exactly as given (no rounding). Whether story points are
 * mandatory for a (team, type) is checked only when a task enters a sprint. Values produced by
 * arithmetic (done + remaining, initial - planned) are compared with equals(), tolerant to float
 * rounding errors (TASK 178), never with ===.
 */
final class StoryPoints
{
    private const EQUALITY_TOLERANCE = 1e-9;

    private function __construct()
    {
    }

    /**
     * @throws InvalidStoryPointsException negative, NAN or infinite
     */
    public static function assertValid(?float $storyPoints): void
    {
        if (null === $storyPoints) {
            return;
        }
        if (!is_finite($storyPoints)) {
            throw InvalidStoryPointsException::notFinite($storyPoints);
        }
        if ($storyPoints < 0) {
            throw InvalidStoryPointsException::negative($storyPoints);
        }
    }

    /**
     * Whether two story points values are equal, up to a tolerance of 1e-9 (0.1 + 0.2 equals 0.3).
     * Both empty (null) are equal; an empty value never equals a number, not even 0.
     */
    public static function equals(?float $a, ?float $b): bool
    {
        if (null === $a || null === $b) {
            return null === $a && null === $b;
        }

        return abs($a - $b) < self::EQUALITY_TOLERANCE;
    }
}
