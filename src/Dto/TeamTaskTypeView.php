<?php

namespace App\Dto;

use App\Entity\TeamTaskType;

/**
 * JSON representation of a type/team association:
 * {"taskType": {"id", "name"}, "requiredApprovals", "storyPointsRequired"}.
 */
final readonly class TeamTaskTypeView
{
    public function __construct(
        public TaskTypeView $taskType,
        public int $requiredApprovals,
        public bool $storyPointsRequired,
    ) {
    }

    public static function fromAssociation(TeamTaskType $association): self
    {
        return new self(
            TaskTypeView::fromTaskType($association->getTaskType()),
            $association->getRequiredApprovals(),
            $association->areStoryPointsRequired(),
        );
    }
}
