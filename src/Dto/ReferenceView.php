<?php

namespace App\Dto;

/**
 * Compact JSON reference to a named entity (project, team, type) embedded in another view:
 * {"id", "name"}.
 */
final readonly class ReferenceView
{
    public function __construct(
        public int $id,
        public string $name,
    ) {
    }
}
