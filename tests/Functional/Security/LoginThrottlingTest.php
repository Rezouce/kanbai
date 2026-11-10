<?php

namespace App\Tests\Functional\Security;

use App\Service\Developer\DeveloperRegistration;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\CacheClearer\CacheClearerInterface;

/**
 * TASK 131: POST /api/login is throttled per (email, IP) couple.
 *
 * Contract:
 * - a few failed attempts are allowed (a typo must not lock the account out), then, after
 *   N failed attempts (N documented in docs/api.md, at most 10), every login attempt for
 *   that email from that IP answers 429 {"error"} in JSON for the duration of the window,
 *   even with the right password, and opens no session;
 * - the limit is per (email, IP): another email from the same IP, or the same email from
 *   another IP, can still log in;
 * - once the window is over, the right password logs in again (200).
 *
 * The kernel is not rebooted between requests, so that the in-memory limiter state of the
 * test environment lasts for the whole window; a new kernel stands for the end of the window.
 */
final class LoginThrottlingTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';
    private const string WRONG_PASSWORD = 'wrong-password';
    private const int MAX_FAILURES_BEFORE_THROTTLING = 10;
    private const int MIN_FAILURES_ALLOWED = 3;
    private const string OTHER_IP = '203.0.113.7';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->endThrottlingWindow();

        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);
        $registration->register('alice@example.com', 'Alice', self::PASSWORD);
        $registration->register('bob@example.com', 'Bob', self::PASSWORD);
    }

    public function testRepeatedFailuresEndWithA429ForTheWholeWindow(): void
    {
        $failures = $this->failUntilThrottled('alice@example.com');

        self::assertGreaterThanOrEqual(self::MIN_FAILURES_ALLOWED, $failures, 'A few typos must not lock the account out.');
        $this->assertTooManyAttempts();

        // Still throttled during the window, even with the right password, and no session is opened.
        $this->login('alice@example.com', self::PASSWORD);
        $this->assertTooManyAttempts();

        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testRightPasswordLogsInAgainOnceTheWindowIsOver(): void
    {
        $this->failUntilThrottled('alice@example.com');
        $this->login('alice@example.com', self::PASSWORD);
        self::assertResponseStatusCodeSame(429);

        $this->endThrottlingWindow();

        $this->login('alice@example.com', self::PASSWORD);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('alice@example.com', $this->responseJson()['email']);

        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(200);
    }

    public function testFailuresBelowTheLimitDoNotPreventTheRightPassword(): void
    {
        for ($i = 0; $i < self::MIN_FAILURES_ALLOWED - 1; ++$i) {
            $this->login('alice@example.com', self::WRONG_PASSWORD);
            self::assertResponseStatusCodeSame(401);
        }

        $this->login('alice@example.com', self::PASSWORD);

        self::assertResponseStatusCodeSame(200);
    }

    public function testAnotherEmailFromTheSameIpIsNotThrottled(): void
    {
        $this->failUntilThrottled('alice@example.com');

        $this->login('bob@example.com', self::WRONG_PASSWORD);
        self::assertResponseStatusCodeSame(401);

        $this->login('bob@example.com', self::PASSWORD);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('bob@example.com', $this->responseJson()['email']);
    }

    public function testTheSameEmailFromAnotherIpIsNotThrottled(): void
    {
        $this->failUntilThrottled('alice@example.com');

        $this->login('alice@example.com', self::PASSWORD, self::OTHER_IP);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('alice@example.com', $this->responseJson()['email']);
    }

    /**
     * Sends wrong passwords until the API answers 429; returns the number of 401 received before.
     */
    private function failUntilThrottled(string $email): int
    {
        for ($failures = 0; $failures <= self::MAX_FAILURES_BEFORE_THROTTLING; ++$failures) {
            $this->login($email, self::WRONG_PASSWORD);
            $status = $this->client->getResponse()->getStatusCode();
            if (429 === $status) {
                return $failures;
            }
            self::assertSame(401, $status, 'A failed login below the limit answers 401.');
        }

        self::fail(\sprintf('POST /api/login never answered 429 after %d failed attempts.', self::MAX_FAILURES_BEFORE_THROTTLING));
    }

    private function assertTooManyAttempts(): void
    {
        self::assertResponseStatusCodeSame(429);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $body = $this->responseJson();
        self::assertArrayHasKey('error', $body);
        self::assertIsString($body['error']);
        self::assertNotSame('', $body['error']);
    }

    /**
     * The test environment keeps the limiter state in memory, inside the container: a new
     * kernel starts with no state, which stands for the end of the window. The database
     * (one transaction per test) survives the reboot. The cache pools are cleared too, in
     * case the state lives in a cache pool.
     */
    private function endThrottlingWindow(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();

        /** @var CacheClearerInterface $clearer */
        $clearer = static::getContainer()->get('cache.global_clearer');
        $clearer->clear('');
    }

    private function login(string $email, string $password, ?string $ip = null): void
    {
        $this->client->getCookieJar()->clear();
        $server = null === $ip ? [] : ['REMOTE_ADDR' => $ip];
        $this->client->jsonRequest('POST', '/api/login', ['email' => $email, 'password' => $password], $server);
    }

    /**
     * @return array<string, mixed>
     */
    private function responseJson(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
