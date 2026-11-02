<?php

namespace App\Service\PasswordReset;

use App\Entity\PasswordResetToken;
use App\Repository\PasswordResetTokenRepository;

/**
 * Resolves the token of a password reset link to its usable token entity.
 */
final class PasswordResetTokenResolver
{
    public function __construct(
        private readonly PasswordResetTokenRepository $tokens,
    ) {
    }

    /**
     * The usable token (unused, not invalidated, not expired, active developer), or null.
     */
    public function findUsable(#[\SensitiveParameter] string $token): ?PasswordResetToken
    {
        if ('' === $token) {
            return null;
        }

        return $this->tokens->findUsableByTokenHash(PasswordResetTokenGenerator::hash($token));
    }
}
