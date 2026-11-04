<?php

namespace App\Service\Sprint;

/** Result of SprintPreparation::prepare(): the items in backlog order and the planned total. */
final readonly class SprintPreparationResult
{
    /**
     * @param list<SprintPreparationItem> $items
     */
    public function __construct(
        public array $items,
        public float $totalPlannedStoryPoints,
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
}
