<?php

namespace App\Service\Task;

use App\Entity\Task;

/**
 * One task of a team backlog, in backlog order.
 *
 * inActiveSprint: the task takes part in a sprint not closed (only listed when the options
 * ask for it). readyForWork: the value of App\Service\Task\ReadyForWork.
 */
final readonly class BacklogEntry
{
    public function __construct(
        public Task $task,
        public bool $inActiveSprint,
        public bool $readyForWork,
    ) {
    }
}
