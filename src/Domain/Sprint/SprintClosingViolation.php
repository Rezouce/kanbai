<?php

namespace App\Domain\Sprint;

/** Why the values entered for a task at the sprint closing are refused (App\Domain\Sprint\SprintClosingRule). */
enum SprintClosingViolation: string
{
    case DoneStoryPointsRequired = 'done_story_points_required';
    case InvalidDoneStoryPoints = 'invalid_done_story_points';
    case RemainingStoryPointsRequired = 'remaining_story_points_required';
    case RemainingStoryPointsNotPositive = 'remaining_story_points_not_positive';
    case RemainingStoryPointsNotZero = 'remaining_story_points_not_zero';
    case CommentRequired = 'comment_required';
}
