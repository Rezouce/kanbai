<?php

namespace App\Service\Sprint;

/** Result of SprintPreparation::prepare(): the items in backlog order, the planned total and its capacity check. */
final readonly class SprintPreparationResult
{
    /**
     * @param list<SprintPreparationItem> $items
     */
    public function __construct(
        public array $items,
        public float $totalPlannedStoryPoints,
        public SprintCapacityCheckResult $capacity,
    ) {
    }

    /** No item has a violation. */
    public function isValid(): bool
    {
        foreach ($this->items as $item) {
            if (null !== $item->violation) {
                return false;
            }
        }

        return true;
    }

    /** Valid values and the capacity warning, if any, confirmed. */
    public function canContinue(): bool
    {
        return $this->isValid() && $this->capacity->allowsContinuing();
    }
}
