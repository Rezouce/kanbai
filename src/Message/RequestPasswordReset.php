<?php

namespace App\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Asynchronous password reset request, handled by App\MessageHandler\RequestPasswordResetHandler.
 *
 * POST /api/password-resets only queues this message, so the HTTP response is the same,
 * in content and in timing, whether the email belongs to an active account or not.
 * The handler sends the email on the "sync" transport (see PasswordResetRequester): a failure
 * is retried, then lands in the "failed" queue, which holds the email address, never the token.
 */
#[AsMessage('async')]
final readonly class RequestPasswordReset
{
    public function __construct(
        public string $email,
    ) {
    }
}
