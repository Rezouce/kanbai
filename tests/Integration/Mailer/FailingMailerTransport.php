<?php

namespace App\Tests\Integration\Mailer;

use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Exception\TransportException;

/**
 * Simulates a mailer transport failure (SMTP down, refused connection...) in the test env.
 *
 * Every Symfony mailer transport (AbstractTransport::send) dispatches a non-queued
 * MessageEvent right before delivering the message: a listener throwing a
 * TransportException there makes the transport fail exactly as a real one would.
 * Messenger (sync:// in the test env) wraps it in a HandlerFailedException, which
 * Mailer::send() unwraps: the caller of MailerInterface::send() gets the TransportException.
 *
 * Queued events (Mailer::send() before routing to Messenger) are left alone: the failure
 * happens at delivery time, as in production.
 */
final class FailingMailerTransport
{
    public const string ERROR = 'Simulated mailer transport failure.';

    private bool $failing = false;
    private \Closure $listener;

    private function __construct(private readonly EventDispatcherInterface $dispatcher)
    {
        $this->listener = function (MessageEvent $event): void {
            if ($this->failing && !$event->isQueued()) {
                throw new TransportException(self::ERROR);
            }
        };
        // Before every other listener (body rendering, message logger of the mailer assertions).
        $this->dispatcher->addListener(MessageEvent::class, $this->listener, 1024);
    }

    public static function install(EventDispatcherInterface $dispatcher): self
    {
        return new self($dispatcher);
    }

    public function fail(): void
    {
        $this->failing = true;
    }

    public function recover(): void
    {
        $this->failing = false;
    }
}
