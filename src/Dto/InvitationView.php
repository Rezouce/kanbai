<?php

namespace App\Dto;

use App\Entity\Invitation;

/**
 * JSON representation of a created invitation ({"id", "email"}). Never carries the
 * token nor its hash: the link travels by email only.
 */
final readonly class InvitationView
{
    public function __construct(
        public int $id,
        public string $email,
    ) {
    }

    public static function fromInvitation(Invitation $invitation): self
    {
        return new self((int) $invitation->getId(), $invitation->getEmail());
    }
}
