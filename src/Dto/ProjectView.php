<?php

namespace App\Dto;

use App\Entity\Project;

/**
 * JSON representation of a project: {"id", "name", "url", "archived"}.
 */
final readonly class ProjectView
{
    public function __construct(
        public int $id,
        public string $name,
        public ?string $url,
        public bool $archived,
    ) {
    }

    public static function fromProject(Project $project): self
    {
        return new self((int) $project->getId(), $project->getName(), $project->getUrl(), $project->isArchived());
    }
}
