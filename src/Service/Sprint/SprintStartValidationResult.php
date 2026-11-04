<?php

namespace App\Service\Sprint;

use App\Entity\Team;

/** Result of SprintStartValidation::validate(): the items in backlog order and the confirmation sent. */
final readonly class SprintStartValidationResult
{
    /**
     * @param list<SprintStartValidationItem> $items
     */
    public function __construct(
        public Team $team,
        public array $items,
        public bool $confirmed,
    ) {
    }

    /** At least one task is without story points while the rules allow it. */
    public function missingStoryPointsWarning(): bool
    {
        return [] !== $this->missingStoryPointsTaskIds();
    }

    /** @return list<int> the tasks without story points allowed by the rules, backlog order */
    public function missingStoryPointsTaskIds(): array
    {
        return self::ids(array_filter($this->items, static fn (SprintStartValidationItem $item): bool => $item->warnsMissingStoryPoints()));
    }

    /** @return list<int> the tasks refused by App\Domain\Sprint\SprintStartRule, backlog order */
    public function excludedTaskIds(): array
    {
        return self::ids(array_filter($this->items, static fn (SprintStartValidationItem $item): bool => null !== $item->violation));
    }

    /** No violation, valid planned values, and the missing story points warning, if any, confirmed. */
    public function canStart(): bool
    {
        foreach ($this->items as $item) {
            if (null !== $item->violation || null !== $item->plannedViolation) {
                return false;
            }
        }

        return !$this->missingStoryPointsWarning() || $this->confirmed;
    }

    /**
     * @param array<SprintStartValidationItem> $items
     *
     * @return list<int>
     */
    private static function ids(array $items): array
    {
        return array_values(array_map(static fn (SprintStartValidationItem $item): int => (int) $item->task->getId(), $items));
    }
}
