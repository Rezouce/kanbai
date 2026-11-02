<?php

namespace App\Service\Invitation;

use App\Entity\Invitation;

/**
 * Result of InvitationSender::invite(): the persisted invitation and its clear token.
 * The clear token exists only here and in the email: never expose it in an API
 * response, never log it.
 */
final readonly class IssuedInvitation
{
    public function __construct(
        public Invitation $invitation,
        #[\SensitiveParameter]
        public string $token,
    ) {
    }
}
