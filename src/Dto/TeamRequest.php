<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/teams and PATCH /api/teams/{id}: {"name"}. Any other field (e.g.
 * "archived") is not mapped, hence ignored. Trimmed by the service.
 */
final readonly class TeamRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255, normalizer: 'trim')]
        public string $name = '',
    ) {
    }
}
