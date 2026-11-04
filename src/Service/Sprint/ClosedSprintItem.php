<?php

namespace App\Service\Sprint;

use App\Entity\Comment;
use App\Entity\SprintOccurrence;

/**
 * One participation of a task in a closed sprint, with its closing comment (TASK 053) if any.
 */
final readonly class ClosedSprintItem
{
    public function __construct(
        public SprintOccurrence $occurrence,
        public ?Comment $closingComment,
    ) {
    }
}
