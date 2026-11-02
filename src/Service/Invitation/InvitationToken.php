<?php

namespace App\Service\Invitation;

/**
 * Invitation tokens: 256 random bits in base64url (43 chars), stored as SHA-256 (hex) only.
 */
final class InvitationToken
{
    private const int TOKEN_BYTES = 32;

    public static function generate(): string
    {
        return sodium_bin2base64(random_bytes(self::TOKEN_BYTES), \SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    public static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }
}
