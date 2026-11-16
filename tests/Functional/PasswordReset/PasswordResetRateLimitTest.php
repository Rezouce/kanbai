<?php

namespace App\Tests\Functional\PasswordReset;

use App\Entity\Developer;
use App\Service\Developer\DeveloperRegistration;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 173: POST /api/password-resets is rate limited, per email and per client IP.
 *
 * - At most EMAIL_LIMIT requests per email (normalized: trimmed, lower-cased) in the
 *   window, and at most IP_LIMIT requests per client IP in one minute.
 * - Beyond a limit, the request is silently dropped: still 202 with the same body
 *   (no account enumeration, no hint of the limit), and no email is sent, so the
 *   previously sent link stays the latest one.
 */
final class PasswordResetRateLimitTest extends WebTestCase
{
    private const int EMAIL_LIMIT = 3;
    private const int IP_LIMIT = 10;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testRequestsBeyondTheEmailLimitAreAcceptedButSendNothing(): void
    {
        $this->register('alice@example.com');

        for ($i = 1; $i <= self::EMAIL_LIMIT; ++$i) {
            $this->requestReset('alice@example.com');
            self::assertResponseStatusCodeSame(202);
            self::assertEmailCount(1, message: "Request #$i must send the link.");
        }
        $acceptedBody = (string) $this->client->getResponse()->getContent();

        for ($i = 1; $i <= 2; ++$i) {
            $this->requestReset('alice@example.com');
            self::assertResponseStatusCodeSame(202);
            self::assertSame($acceptedBody, (string) $this->client->getResponse()->getContent());
            self::assertEmailCount(0, message: 'Requests beyond the limit must not send any email.');
        }
    }

    public function testTheEmailLimitIgnoresCaseAndSurroundingSpaces(): void
    {
        $this->register('alice@example.com');

        $this->requestReset('alice@example.com');
        $this->requestReset('ALICE@example.com');
        $this->requestReset(' Alice@Example.COM ');
        self::assertEmailCount(1);

        $this->requestReset('aLiCe@eXaMpLe.CoM');

        self::assertResponseStatusCodeSame(202);
        self::assertEmailCount(0);
    }

    public function testTheEmailLimitDoesNotAffectOtherAccounts(): void
    {
        $this->register('alice@example.com');
        $this->register('bob@example.com');
        for ($i = 0; $i <= self::EMAIL_LIMIT; ++$i) {
            $this->requestReset('alice@example.com');
        }
        self::assertEmailCount(0);

        $this->requestReset('bob@example.com');

        self::assertResponseStatusCodeSame(202);
        self::assertEmailCount(1);
    }

    public function testRequestsBeyondTheIpLimitAreAcceptedButSendNothing(): void
    {
        $this->register('alice@example.com');
        // Unknown emails send nothing but count for the client IP.
        for ($i = 1; $i <= self::IP_LIMIT; ++$i) {
            $this->requestReset("nobody$i@example.com", '203.0.113.7');
            self::assertResponseStatusCodeSame(202);
        }

        $this->requestReset('alice@example.com', '203.0.113.7');

        self::assertResponseStatusCodeSame(202);
        self::assertEmailCount(0, message: 'The IP limit is reached: no email.');

        $this->requestReset('alice@example.com', '198.51.100.20');

        self::assertResponseStatusCodeSame(202);
        self::assertEmailCount(1, message: 'Another client IP is not limited.');
    }

    private function requestReset(string $email, string $ip = '127.0.0.1'): void
    {
        $this->client->jsonRequest('POST', '/api/password-resets', ['email' => $email], ['REMOTE_ADDR' => $ip]);
    }

    private function register(string $email): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, 'Developer', 'S3cret-password!');
    }
}
