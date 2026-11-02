<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PATCH /api/me: {"name"}. Only the name can be changed; any other field sent
 * (email, password, MCP token...) is not mapped, hence ignored. Trimmed by the service.
 */
final readonly class AccountUpdateRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255, normalizer: 'trim')]
        public string $name = '',
    ) {
    }
}
