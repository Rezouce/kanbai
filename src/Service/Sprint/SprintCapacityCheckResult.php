<?php

namespace App\Service\Sprint;

use App\Domain\Sprint\CapacityDeviation;

/** Result of SprintCapacityCheck::check(). */
final readonly class SprintCapacityCheckResult
{
    public function __construct(
        public ?float $averageDoneStoryPoints,
        public ?float $deviation,
        public bool $warning,
        public bool $confirmed,
        public float $plannedStoryPoints = 0.0,
    ) {
    }

    /** The deviation in percent, rounded; null without deviation. */
    public function deviationPercent(): ?int
    {
        return CapacityDeviation::percent($this->deviation);
    }

    public function thresholdPercent(): int
    {
        return CapacityDeviation::thresholdPercent();
    }

    /** No warning, or the warning was confirmed. */
    public function allowsContinuing(): bool
    {
        return !$this->warning || $this->confirmed;
    }
}
