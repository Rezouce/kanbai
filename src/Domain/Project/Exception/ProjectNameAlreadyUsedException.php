<?php

namespace App\Domain\Project\Exception;

/**
 * Thrown when creating or renaming a project with a name already used by another project,
 * compared case-insensitively after trim (archived projects included).
 */
final class ProjectNameAlreadyUsedException extends \DomainException
{
    public static function forName(string $name, ?\Throwable $previous = null): self
    {
        return new self(\sprintf('A project named "%s" already exists (archived projects included).', $name), previous: $previous);
    }
}
