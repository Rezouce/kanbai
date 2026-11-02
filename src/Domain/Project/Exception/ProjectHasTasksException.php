<?php

namespace App\Domain\Project\Exception;

/**
 * Thrown when deleting a project still referenced by at least one task (archived ones included).
 */
final class ProjectHasTasksException extends \DomainException
{
    public static function forProject(string $name): self
    {
        return new self(\sprintf('Project "%s" still has tasks and cannot be deleted: archive it instead.', $name));
    }
}
