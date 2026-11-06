<?php

namespace App\Service\Task;

use App\Entity\Developer;

/**
 * Archiving of a task as an entry of its history: who archived it, when, and the mandatory
 * deletion comment.
 */
final readonly class TaskArchiveEntry
{
    public function __construct(
        public ?Developer $archivedBy,
        public \DateTimeImmutable $archivedAt,
        public string $comment,
    ) {
    }
}
