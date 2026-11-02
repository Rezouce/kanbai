<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PATCH /api/projects/{id}: {"name"?, "url"?}. An absent name is left unchanged.
 * A null url cannot be told apart from an absent one here: the controller checks whether
 * the "url" key is present in the payload ("url": null or "" clears it). Any other field
 * (e.g. "archived") is ignored. The URL is validated by the entity.
 */
final readonly class ProjectUpdateRequest
{
    public function __construct(
        #[Assert\NotBlank(allowNull: true, normalizer: 'trim')]
        #[Assert\Length(max: 255, normalizer: 'trim')]
        public ?string $name = null,
        public ?string $url = null,
    ) {
    }
}
