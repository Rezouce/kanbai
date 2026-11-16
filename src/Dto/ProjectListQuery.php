<?php

namespace App\Dto;

/**
 * Query string of GET /api/projects: ?includeArchived=1 also lists archived projects;
 * a non-blank ?q= switches to the autocomplete search (active projects only, plus the
 * matching archived ones when includeArchived is set).
 */
final readonly class ProjectListQuery
{
    public function __construct(
        public bool $includeArchived = false,
        public string $q = '',
    ) {
    }
}
