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
 * works. SendEmailMessage is routed to the async transport (config/packages/messenger.yaml),
 * so send() only queues the email: the previous links are invalidated before the email is
 * really delivered, and a delivery failure later (in the worker) does not restore them.
 * Concurrent requests for one developer are serialized by a lock (symfony/lock), so the
 * last email queued carries the only valid link.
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

            // Queued (async transport) before the tokens change: only a failure to queue it propagates
            // and leaves the previous link valid; a later delivery failure does not.
            // Queued while holding the lock, so that the last email queued carries the only valid link.
            $this->mailer->send(
                new TemplatedEmail()
                    ->to($developer->getEmail())
                    ->subject('Reset your Kanbai password')
                    ->htmlTemplate('emails/password_reset.html.twig')
                    ->textTemplate('emails/password_reset.txt.twig')
                    ->context([
                        'developerName' => $developer->getName(),
                        'resetUrl' => $this->urls->spaPage('reset-password/'.$token),
                        'lifetime' => PasswordResetToken::LIFETIME,
                    ]),
            );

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
