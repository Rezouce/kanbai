<?php

namespace App\Domain\Sprint;

/** Why a selected task cannot enter a sprint at its start (App\Domain\Sprint\SprintStartRule). */
enum SprintStartViolation: string
{
    case NotReadyForWork = 'not_ready_for_work';
    case MissingRequiredStoryPoints = 'missing_required_story_points';
}
