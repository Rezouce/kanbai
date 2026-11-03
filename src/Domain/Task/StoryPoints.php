<?php

namespace App\Domain\Task;

use App\Domain\Task\Exception\InvalidStoryPointsException;

/**
 * Story points value rules, the single place enforcing them (Task::setStoryPoints(), hence
 * creation, editing and, later, MCP): null (empty) or any finite number >= 0, any precision,
 * no increment imposed, kept exactly as given (no rounding). Whether story points are
 * mandatory for a (team, type) is checked only when a task enters a sprint.
 */
final class StoryPoints
{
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
}
