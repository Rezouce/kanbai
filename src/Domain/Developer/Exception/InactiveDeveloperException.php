<?php

namespace App\Domain\Developer\Exception;

/**
 * Thrown when a deactivated developer acts (e.g. assigns himself a task). Normally
 * unreachable through the API, where deactivated sessions are invalidated (see
 * Developer::isEqualTo()), but use cases refuse it themselves (MCP, commands).
 */
final class InactiveDeveloperException extends \DomainException
{
    public static function forDeveloper(?int $developerId): self
    {
        return new self(\sprintf('Developer %d is deactivated.', (int) $developerId));
    }
}
