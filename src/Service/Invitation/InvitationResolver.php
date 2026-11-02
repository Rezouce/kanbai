<?php

namespace App\Service\Invitation;

use App\Entity\Invitation;
use App\Repository\InvitationRepository;

/**
 * Resolves the token of an invitation link to its pending invitation.
 */
final class InvitationResolver
{
    public function __construct(
        private readonly InvitationRepository $invitations,
    ) {
    }

    /**
     * The pending invitation of this token, or null (unknown, consumed or invalidated).
     * Invitations never expire.
     */
    public function findPendingByToken(#[\SensitiveParameter] string $token): ?Invitation
    {
        if ('' === $token) {
            return null;
        }

        return $this->invitations->findPendingByTokenHash(InvitationToken::hash($token));
    }
}
