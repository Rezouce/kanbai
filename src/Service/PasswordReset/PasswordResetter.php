<?php

namespace App\Service\PasswordReset;

use App\Domain\PasswordReset\Exception\InvalidResetTokenException;
use App\Dto\NewPasswordRequest;
use App\Repository\PasswordResetTokenRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Replaces a developer's password through a reset link (TASK 015).
 *
 * The new password is hashed and the token marked used in one transaction. Concurrent
 * uses of the same token are serialized by a lock on the token hash (symfony/lock) and
 * by a SELECT ... FOR UPDATE on the token: only one of them succeeds.
 */
final class PasswordResetter
{
    public function __construct(
        private readonly PasswordResetTokenRepository $tokens,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly ValidatorInterface $validator,
        private readonly LockFactory $lockFactory,
    ) {
    }

    /**
     * @throws ValidationFailedException  when the password is blank (the token stays usable)
     * @throws InvalidResetTokenException when the token is unknown, used, invalidated or expired,
     *                                    or its developer was deactivated
     */
    public function reset(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $plainPassword): void
    {
        $request = new NewPasswordRequest($plainPassword);
        $violations = $this->validator->validate($request);
        if (\count($violations) > 0) {
            throw new ValidationFailedException($request, $violations);
        }

        if ('' === $token) {
            throw InvalidResetTokenException::create();
        }

        $tokenHash = PasswordResetTokenGenerator::hash($token);
        $lock = $this->lockFactory->createLock('password-reset-token-'.$tokenHash);
        $lock->acquire(true);

        try {
            $this->entityManager->wrapInTransaction(function () use ($tokenHash, $plainPassword): void {
                $resetToken = $this->tokens->findUsableByTokenHash($tokenHash, LockMode::PESSIMISTIC_WRITE);
                if (null === $resetToken) {
                    throw InvalidResetTokenException::create();
                }

                $developer = $resetToken->getDeveloper();
                $developer->setPassword($this->hasher->hashPassword($developer, $plainPassword));
                $resetToken->markUsed();

                $this->entityManager->flush();
            });
        } finally {
            $lock->release();
        }
    }
}
