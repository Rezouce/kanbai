<?php

namespace App\Service\Sprint;

use App\Domain\Sprint\SprintStartViolation;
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

    /**
     * @return list<int> the tasks in violation "missing_required_story_points" (TASK 163): excluded from the
     *                   start, whatever their planned value, instead of blocking it; backlog order
     */
    public function excludedTaskIds(): array
    {
        return self::ids(array_filter($this->items, static fn (SprintStartValidationItem $item): bool => SprintStartViolation::MissingRequiredStoryPoints === $item->violation));
    }

    /** @return list<int> the tasks in violation "not_ready_for_work": they refuse the start, backlog order */
    public function refusedTaskIds(): array
    {
        return self::ids(array_filter($this->items, static fn (SprintStartValidationItem $item): bool => SprintStartViolation::NotReadyForWork === $item->violation));
    }

    /** @return list<SprintStartValidationItem> the items not excluded (they would enter the sprint), backlog order */
    public function keptItems(): array
    {
        return array_values(array_filter($this->items, static fn (SprintStartValidationItem $item): bool => SprintStartViolation::MissingRequiredStoryPoints !== $item->violation));
    }

    /** A kept item has an invalid planned value. */
    public function hasInvalidPlannedValue(): bool
    {
        foreach ($this->keptItems() as $item) {
            if (null !== $item->plannedViolation) {
                return true;
            }
        }

        return false;
    }

    /**
     * No refused task, valid planned values among the kept tasks, at least one kept task, and the missing
     * story points warning, if any, confirmed.
     */
    public function canStart(): bool
    {
        if ([] !== $this->refusedTaskIds() || $this->hasInvalidPlannedValue() || [] === $this->keptItems()) {
            return false;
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
