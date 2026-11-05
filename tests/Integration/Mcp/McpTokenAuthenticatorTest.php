<?php

namespace App\Tests\Integration\Mcp;

use App\Entity\Developer;
use App\Security\McpTokenAuthenticator;
use App\Service\Developer\AccountActivation;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\McpTokenManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * TASK 059 / 060: the firewall authenticator of the MCP endpoint maps a personal MCP token
 * to its developer, the same developer the rest of the application would see.
 */
final class McpTokenAuthenticatorTest extends KernelTestCase
{
    private DeveloperRegistration $registration;
    private McpTokenManager $tokens;
    private AccountActivation $activation;
    private EntityManagerInterface $entityManager;
    private McpTokenAuthenticator $authenticator;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->registration = $container->get(DeveloperRegistration::class);
        $this->tokens = $container->get(McpTokenManager::class);
        $this->activation = $container->get(AccountActivation::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->authenticator = new McpTokenAuthenticator($this->tokens);
    }

    public function testOnlyBearerAuthorizationIsSupported(): void
    {
        self::assertFalse($this->authenticator->supports(Request::create('/mcp', 'POST')));
        self::assertFalse($this->authenticator->supports(Request::create('/mcp', 'POST', server: [
            'HTTP_AUTHORIZATION' => 'Basic dXNlcjpwYXNz',
        ])));
        self::assertTrue($this->authenticator->supports(Request::create('/mcp', 'POST', server: [
            'HTTP_AUTHORIZATION' => 'Bearer some-token',
        ])));
    }

    public function testValidTokenIsAssociatedWithItsDeveloper(): void
    {
        $alice = $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!');
        $token = $this->tokens->reveal($alice);

        $passport = $this->authenticator->authenticate($this->requestWithToken($token));

        $user = $passport->getBadge(UserBadge::class)?->getUser();
        self::assertInstanceOf(Developer::class, $user);
        self::assertSame($alice->getId(), $user->getId());
        self::assertSame('alice@example.com', $user->getEmail());
    }

    public function testUnknownTokenIsRefused(): void
    {
        $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!');

        $this->expectException(UserNotFoundException::class);

        $this->authenticator->authenticate($this->requestWithToken('unknown-token'))->getBadge(UserBadge::class)?->getUser();
    }

    public function testTokenOfDeactivatedDeveloperIsRefused(): void
    {
        $alice = $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!');
        $bob = $this->registration->register('bob@example.com', 'Bob', 'S3cret-password!');
        $token = $this->tokens->reveal($alice);

        $this->activation->deactivate($alice, $bob);
        $this->entityManager->flush();

        $this->expectException(UserNotFoundException::class);

        $this->authenticator->authenticate($this->requestWithToken($token))->getBadge(UserBadge::class)?->getUser();
    }

    private function requestWithToken(string $token): Request
    {
        return Request::create('/mcp', 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
    }
}
