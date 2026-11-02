<?php

namespace App\MessageHandler;

use App\Message\RequestPasswordReset;
use App\Service\PasswordReset\PasswordResetRequester;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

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
