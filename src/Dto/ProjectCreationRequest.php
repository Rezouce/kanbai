<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/projects: {"name", "url"?}. Any other field (e.g. "archived") is not
 * mapped, hence ignored. Trimmed by the service; the URL is validated by the entity
 * (missing, null, empty or blank means "no URL").
 */
final readonly class ProjectCreationRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255, normalizer: 'trim')]
        public string $name = '',
        public ?string $url = null,
    ) {
    }
}
