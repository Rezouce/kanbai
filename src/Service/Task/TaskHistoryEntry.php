<?php

namespace App\Service\Task;

use App\Entity\Blockage;
use App\Entity\Comment;
use App\Entity\SprintOccurrence;

/**
 * One participation of a task in a sprint (closed or active), with its closing comment (TASK 053)
 * if any and the blockages of the task overlapping the participation.
 */
final readonly class TaskHistoryEntry
{
    /**
     * @param list<Blockage> $blockages
     */
    public function __construct(
        public SprintOccurrence $occurrence,
        public ?Comment $closingComment,
        public array $blockages,
    ) {
    }
}
