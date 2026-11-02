<?php

namespace App\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Asynchronous password reset request, handled by App\MessageHandler\RequestPasswordResetHandler.
 *
 * POST /api/password-resets only queues this message, so the HTTP response is the same,
 * in content and in timing, whether the email belongs to an active account or not.
 */
#[AsMessage('async')]
final readonly class RequestPasswordReset
{
    public function __construct(
        public string $email,
    ) {
    }
}
