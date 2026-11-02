<?php

namespace App\Dto;

use App\Entity\TaskType;

/**
 * JSON representation of a task type: {"id", "name"}.
 */
final readonly class TaskTypeView
{
    public function __construct(
        public int $id,
        public string $name,
    ) {
    }

    public static function fromTaskType(TaskType $taskType): self
    {
        return new self((int) $taskType->getId(), $taskType->getName());
    }
}
