<?php

namespace App\MessageHandler;

use App\Message\RequestPasswordReset;
use App\Service\PasswordReset\PasswordResetRequester;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs in the worker: the reset email is sent synchronously from here (PasswordResetRequester),
 * so an SMTP failure surfaces in this handler (retry, then "failed" queue).
 */
#[AsMessageHandler]
final class RequestPasswordResetHandler
{
    public function __construct(
        private readonly PasswordResetRequester $requester,
    ) {
    }

    public function __invoke(RequestPasswordReset $message): void
    {
        $this->requester->request($message->email);
    }
}
