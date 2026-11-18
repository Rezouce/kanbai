<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Fields of POST /api/invitations/{token}/accept (multipart/form-data): "name", "password".
 * The avatar file is a separate argument; any "email" field is ignored (the account
 * email is always the invitation's).
 */
final readonly class InvitationAcceptanceRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255, normalizer: 'trim')]
        public string $name = '',
        #[\SensitiveParameter]
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(min: 12, max: 4096)]
        public string $password = '',
    ) {
    }
}
