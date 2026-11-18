<?php

namespace App\Tests\Functional\PasswordReset;

use App\Service\Developer\DeveloperRegistration;
use App\Tests\Integration\PasswordReset\PasswordResetRawRow;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Mime\Email;

/**
 * TASK 191: the clear reset link never reaches a persistent Messenger transport.
 *
 * In production the "async" transport (and the "failed" one) store the serialized
 * messages in the messenger_messages table: an email queued there would expose the
 * "/reset-password/<token>" URL (the database only keeps its SHA-256 hash) to anyone
 * reading the database. Only the "sync" transport keeps nothing.
 *
 * The test env routes "async" to sync:// (config/packages/messenger.yaml), so the table
 * itself stays empty whatever the routing: every message sent to a transport is captured
 * (SendMessageToTransportsEvent) and the ones sent to another transport than "sync" must
 * not carry the token.
 */
final class PasswordResetLinkNotQueuedTest extends WebTestCase
{
    private KernelBrowser $client;

    /** @var list<array{transports: list<string>, serialized: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Same container (and event dispatcher) for every request of a test.
        $this->client->disableReboot();

        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $dispatcher->addListener(SendMessageToTransportsEvent::class, function (SendMessageToTransportsEvent $event): void {
            $this->sent[] = [
                'transports' => array_map('strval', array_keys($event->getSenders())),
                'serialized' => serialize($event->getEnvelope()->getMessage()),
            ];
        });

        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);
        $registration->register('alice@example.com', 'Alice', 'S3cret-password!');
    }

    public function testResetLinkIsNotSentToAPersistentTransport(): void
    {
        $this->client->jsonRequest('POST', '/api/password-resets', ['email' => 'alice@example.com']);
        self::assertResponseStatusCodeSame(202);
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        $token = PasswordResetRawRow::tokenFrom($message);

        $carryingTheToken = array_values(array_filter(
            $this->sent,
            static fn (array $sent): bool => str_contains($sent['serialized'], $token),
        ));
        self::assertNotEmpty($carryingTheToken, 'The reset email is sent through Messenger.');
        foreach ($carryingTheToken as $sent) {
            self::assertSame(['sync'], $sent['transports'], 'A message carrying the reset link is only sent to the "sync" transport.');
        }

        // The request itself is still queued (same answer whether the account exists or not),
        // with the email only.
        $queued = array_filter($this->sent, static fn (array $sent): bool => ['sync'] !== $sent['transports']);
        self::assertNotEmpty($queued, 'The password reset request is still handled asynchronously.');
    }

    public function testNoMessengerRowContainsTheToken(): void
    {
        $this->client->jsonRequest('POST', '/api/password-resets', ['email' => 'alice@example.com']);
        self::assertResponseStatusCodeSame(202);
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        $token = PasswordResetRawRow::tokenFrom($message);

        /** @var Connection $connection */
        $connection = static::getContainer()->get(Connection::class);
        $bodies = $connection->fetchFirstColumn('SELECT body FROM messenger_messages');
        foreach ($bodies as $body) {
            self::assertStringNotContainsString($token, (string) $body);
        }
    }
}
