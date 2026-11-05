<?php

namespace App\Service\Developer;

use App\Entity\Developer;
use App\Repository\DeveloperRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Personal MCP tokens of developers.
 *
 * A token is 256 random bits, encoded in base64url (43 chars). It is never stored in clear:
 * - its SHA-256 hash (unique column) is used to authenticate MCP calls;
 * - a copy encrypted with sodium crypto_secretbox (key: env MCP_TOKEN_ENCRYPTION_KEY)
 *   lets its owner display it again in the account settings.
 *
 * Never log a token (clear or encrypted).
 */
final class McpTokenManager
{
    private const int TOKEN_BYTES = 32;

    public function __construct(
        private readonly DeveloperRepository $developers,
        #[Autowire(env: 'MCP_TOKEN_ENCRYPTION_KEY')]
        #[\SensitiveParameter]
        private readonly string $encryptionKey,
    ) {
    }

    /**
     * Generates a new token for the developer (replacing any previous one). Does not flush.
     */
    public function assignNewToken(Developer $developer): void
    {
        $token = sodium_bin2base64(random_bytes(self::TOKEN_BYTES), \SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);

        $developer->setMcpToken(self::hash($token), $this->encrypt($token));

        sodium_memzero($token);
    }

    /**
     * Returns the clear token of the developer, for display to its owner only.
     */
    public function reveal(Developer $developer): string
    {
        $encrypted = $developer->getMcpTokenEncrypted();
        if (null === $encrypted) {
            throw new \LogicException('This developer has no MCP token.');
        }

        $payload = sodium_base642bin($encrypted, \SODIUM_BASE64_VARIANT_ORIGINAL);
        if (\strlen($payload) <= \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new \RuntimeException('The stored MCP token is malformed.');
        }

        $token = sodium_crypto_secretbox_open(
            substr($payload, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($payload, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key(),
        );

        if (false === $token || !hash_equals((string) $developer->getMcpTokenHash(), self::hash($token))) {
            throw new \RuntimeException('The stored MCP token cannot be decrypted (wrong MCP_TOKEN_ENCRYPTION_KEY?).');
        }

        return $token;
    }

    /**
     * Finds the active developer owning this token, or null (unknown token, deactivated account).
     */
    public function findActiveDeveloperByToken(#[\SensitiveParameter] string $token): ?Developer
    {
        if ('' === $token) {
            return null;
        }

        return $this->developers->findActiveOneByMcpTokenHash(self::hash($token));
    }

    /**
     * SHA-256 hex digest of a clear token: the value stored in the database and the only
     * form the MCP firewall identifies a token by (never the clear token itself).
     */
    public static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    private function encrypt(#[\SensitiveParameter] string $token): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return sodium_bin2base64(
            $nonce.sodium_crypto_secretbox($token, $nonce, $this->key()),
            \SODIUM_BASE64_VARIANT_ORIGINAL,
        );
    }

    private function key(): string
    {
        if (!preg_match('/^[0-9a-f]{64}$/i', $this->encryptionKey)) {
            throw new \LogicException('MCP_TOKEN_ENCRYPTION_KEY must be 32 bytes encoded in hex (64 characters).');
        }

        return sodium_hex2bin($this->encryptionKey);
    }
}
