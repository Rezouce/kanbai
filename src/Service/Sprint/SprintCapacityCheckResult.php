<?php

namespace App\Service\Sprint;

/** Result of SprintCapacityCheck::check(). */
final readonly class SprintCapacityCheckResult
{
    public function __construct(
        public ?float $averageDoneStoryPoints,
        public ?float $deviation,
        public bool $warning,
        public bool $confirmed,
    ) {
    }

    /** No warning, or the warning was confirmed. */
    public function allowsContinuing(): bool
    {
        return !$this->warning || $this->confirmed;
    }
}
