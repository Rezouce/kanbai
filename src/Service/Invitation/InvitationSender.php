<?php

namespace App\Service\Invitation;

use App\Domain\Invitation\Exception\EmailAlreadyRegisteredException;
use App\Entity\Developer;
use App\Entity\Invitation;
use App\Repository\DeveloperRepository;
use App\Repository\InvitationRepository;
use App\Service\Url\PublicUrlGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Mailer\MailerInterface;

/**
 * Invites someone to create a developer account: creates the invitation and emails
 * the account creation link "<DEFAULT_URI>/invitations/<token>" (an SPA page).
 *
 * Inviting an already invited (pending) email invalidates the previous invitation once
 * the new email has been sent: only the newest link works. If the mailer fails, nothing
 * is persisted, the previous link stays valid and the mailer's exception propagates. Concurrent invitations to the same email are serialized
 * by a lock on the email (symfony/lock), and the database guarantees at most one
 * pending invitation per email (partial unique index uniq_invitation_pending_email).
 */
final class InvitationSender
{
    public function __construct(
        private readonly DeveloperRepository $developers,
        private readonly InvitationRepository $invitations,
        private readonly EntityManagerInterface $entityManager,
        private readonly LockFactory $lockFactory,
        private readonly MailerInterface $mailer,
        private readonly PublicUrlGenerator $urls,
    ) {
    }

    /**
     * @throws EmailAlreadyRegisteredException when a developer account (even deactivated) uses this email
     */
    public function invite(Developer $inviter, string $email): IssuedInvitation
    {
        $email = Invitation::normalizeEmail($email);

        $lock = $this->lockFactory->createLock('invitation-email-'.hash('sha256', $email));
        $lock->acquire(true);

        try {
            if (null !== $this->developers->findOneByEmail($email)) {
                throw EmailAlreadyRegisteredException::forEmail($email);
            }

            $token = InvitationToken::generate();
            $invitation = new Invitation($email, InvitationToken::hash($token), $inviter);

            // Sent first: if the mailer fails, its exception propagates and the previous link stays valid.
            // Sent while holding the lock, so that the last email sent carries the only valid link.
            // Forced onto the "sync" Messenger transport (X-Bus-Transport): an SMTP failure must reach
            // this method, not be queued on "async".
            $message = new TemplatedEmail()
                    ->to($email)
                    ->subject('Invitation to join Kanbai')
                    ->htmlTemplate('emails/invitation.html.twig')
                    ->textTemplate('emails/invitation.txt.twig')
                    ->context([
                        'inviterName' => $inviter->getName(),
                        'invitationUrl' => $this->urls->spaPage('invitations/'.$token),
                    ]);
            $message->getHeaders()->addTextHeader('X-Bus-Transport', 'sync');
            $this->mailer->send($message);

            $this->entityManager->wrapInTransaction(function () use ($email, $invitation): void {
                foreach ($this->invitations->findPendingByEmail($email) as $previous) {
                    $previous->invalidate();
                }
                // Invalidations first: the new pending row must not meet the old one in the partial unique index.
                $this->entityManager->flush();

                $this->entityManager->persist($invitation);
                $this->entityManager->flush();
            });

            return new IssuedInvitation($invitation, $token);
        } finally {
            $lock->release();
        }
    }
}
