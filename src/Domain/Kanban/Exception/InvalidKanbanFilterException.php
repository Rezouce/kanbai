<?php

namespace App\Domain\Kanban\Exception;

/**
 * Thrown when a filter of the team Kanban has an invalid value (non-integer id, empty value,
 * unknown status). HTTP: 422 {"error"}.
 */
final class InvalidKanbanFilterException extends \DomainException
{
}
