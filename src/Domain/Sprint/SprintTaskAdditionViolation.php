<?php

namespace App\Domain\Sprint;

/**
 * Why a task cannot be added to an active sprint (App\Domain\Sprint\SprintTaskAdditionRule).
 */
enum SprintTaskAdditionViolation: string
{
    case AlreadyInSprint = 'already_in_sprint';
    case Blocked = 'blocked';
    case NotReadyForWork = 'not_ready_for_work';
    case MissingRequiredStoryPoints = 'missing_required_story_points';
}
