<?php

namespace App\Domain\Sprint;

/** Why a planned (forecast) story points value is refused, see PlannedStoryPoints::check(). */
enum PlannedStoryPointsViolation: string
{
    case Negative = 'negative';
    case Missing = 'missing';
    case ExceedsEstimate = 'exceeds_estimate';
}
