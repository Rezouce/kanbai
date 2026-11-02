<?php

namespace App\Tests\Functional\PasswordReset;

use App\Service\Developer\DeveloperRegistration;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * The password can only be replaced through the reset link: the account settings
 * expose no password change.
 */
final class NoDirectPasswordChangeTest extends WebTestCase
{
    private const string OLD_PASSWORD = 'S3cret-password!';
    private const string NEW_PASSWORD = 'N3w-password-2026!';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testNoRouteOtherThanPasswordResetsMentionsAPassword(): void
    {
        /** @var RouterInterface $router */
        $router = static::getContainer()->get(RouterInterface::class);

        $offending = [];
        foreach ($router->getRouteCollection() as $name => $route) {
            $path = $route->getPath();
            if (false !== stripos($path, 'password') && !str_starts_with($path, '/api/password-resets')) {
                $offending[] = $name.' '.$path;
            }
        }

        self::assertSame([], $offending, 'No route other than /api/password-resets may deal with passwords.');
    }

    /**
     * @param array<string, string> $payload
     */
    #[DataProvider('passwordPayloads')]
    public function testPatchingTheProfileDoesNotChangeThePassword(array $payload): void
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);
        $alice = $registration->register('alice@example.com', 'Alice', self::OLD_PASSWORD);
        $this->client->loginUser($alice);

        $this->client->jsonRequest('PATCH', '/api/me', $payload);

        self::assertContains($this->client->getResponse()->getStatusCode(), [200, 204, 400, 404, 405, 422]);

        $this->login('alice@example.com', self::NEW_PASSWORD);
        self::assertResponseStatusCodeSame(401);

        $this->login('alice@example.com', self::OLD_PASSWORD);
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function passwordPayloads(): iterable
    {
        yield 'password alone' => [['password' => self::NEW_PASSWORD]];
        yield 'password with a name' => [['name' => 'Alice Renamed', 'password' => self::NEW_PASSWORD]];
        yield 'plainPassword' => [['name' => 'Alice Renamed', 'plainPassword' => self::NEW_PASSWORD]];
    }

    private function login(string $email, string $password): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->jsonRequest('POST', '/api/login', ['email' => $email, 'password' => $password]);
    }
}
