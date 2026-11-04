<?php

namespace App\Service\Sprint;

use App\Entity\Sprint;

/** Result of SprintClosingPreparation::validate(): every task of the sprint, in its order. */
final readonly class SprintClosingValidationResult
{
    /**
     * @param list<SprintClosingValidationItem> $items
     */
    public function __construct(
        public Sprint $sprint,
        public array $items,
    ) {
    }

    /** No task has a violation. */
    public function canClose(): bool
    {
        foreach ($this->items as $item) {
            if ([] !== $item->violations) {
                return false;
            }
        }

        return true;
    }
}
