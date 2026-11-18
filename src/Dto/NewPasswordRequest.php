<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/password-resets/{token}: {"password"} (the new clear password).
 */
final readonly class NewPasswordRequest
{
    public function __construct(
        #[\SensitiveParameter]
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(min: 12, max: 4096)]
        public string $password = '',
    ) {
    }
}
