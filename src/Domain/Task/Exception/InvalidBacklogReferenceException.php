<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when the reference of a backlog reordering (task placed before / after it) cannot
 * serve as an anchor: it belongs to another team, is archived, or is the moved task itself.
 * HTTP: 422 {"error"}. Nothing is changed.
 */
final class InvalidBacklogReferenceException extends \DomainException
{
    public const string CODE = 'invalid_backlog_reference';

    public static function otherTeam(): self
    {
        return new self('The reference task belongs to another team.');
    }

    public static function archived(): self
    {
        return new self('The reference task is archived.');
    }

    public static function itself(): self
    {
        return new self('A task cannot be placed relative to itself.');
    }
}
