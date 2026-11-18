<?php

namespace App\Service\PasswordReset;

use App\Entity\PasswordResetToken;
use App\Repository\DeveloperRepository;
use App\Repository\PasswordResetTokenRepository;
use App\Service\Url\PublicUrlGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Mailer\MailerInterface;

/**
 * Issues a password reset link: creates a token and emails
 * "<DEFAULT_URI>/reset-password/<token>" (an SPA page) to the active developer with
 * this email. Unknown emails and deactivated accounts are silently ignored (no token,
 * no email): callers must answer the same way whatever happens here.
 *
 * A new request invalidates the developer's previous pending tokens: only the newest link
 * works. The email is sent on the "sync" Messenger transport (header X-Bus-Transport, like
 * the invitations) although SendEmailMessage is routed to "async" by default: the clear link
 * is never stored in messenger_messages, and a delivery failure reaches request() before
 * the previous links are invalidated, so the previous link stays valid. (The request itself,
 * App\Message\RequestPasswordReset, is async: the failure is retried by the worker, then
 * ends in the "failed" queue, which holds the email address only, not the token.)
 * Concurrent requests for one developer are serialized by a lock (symfony/lock), so the
 * last email sent carries the only valid link.
 */
final class PasswordResetRequester
{
    public function __construct(
        private readonly DeveloperRepository $developers,
        private readonly PasswordResetTokenRepository $tokens,
        private readonly EntityManagerInterface $entityManager,
        private readonly LockFactory $lockFactory,
        private readonly MailerInterface $mailer,
        private readonly PublicUrlGenerator $urls,
    ) {
    }

    public function request(string $email): void
    {
        $developer = $this->developers->findOneByEmail(mb_strtolower(trim($email)));
        if (null === $developer || !$developer->isActive()) {
            return;
        }

        $lock = $this->lockFactory->createLock('password-reset-developer-'.$developer->getId());
        $lock->acquire(true);

        try {
            $token = PasswordResetTokenGenerator::generate();
            $resetToken = new PasswordResetToken($developer, PasswordResetTokenGenerator::hash($token));

            // Sent before the tokens change: if the mailer fails, its exception propagates and the previous
            // link stays valid. Sent while holding the lock, so that the last email sent carries the only valid link.
            // Forced onto the "sync" Messenger transport (X-Bus-Transport), like the invitations: the email
            // carries the clear link, which must never be stored in messenger_messages (queue or "failed").
            $message = new TemplatedEmail()
                ->to($developer->getEmail())
                ->subject('Reset your Kanbai password')
                ->htmlTemplate('emails/password_reset.html.twig')
                ->textTemplate('emails/password_reset.txt.twig')
                ->context([
                    'developerName' => $developer->getName(),
                    'resetUrl' => $this->urls->spaPage('reset-password/'.$token),
                    'lifetime' => PasswordResetToken::LIFETIME,
                ]);
            $message->getHeaders()->addTextHeader('X-Bus-Transport', 'sync');
            $this->mailer->send($message);

            $this->entityManager->wrapInTransaction(function () use ($developer, $resetToken): void {
                foreach ($this->tokens->findPendingByDeveloper($developer) as $previous) {
                    $previous->invalidate();
                }

                $this->entityManager->persist($resetToken);
                $this->entityManager->flush();
            });
        } finally {
            $lock->release();
        }
    }
}
