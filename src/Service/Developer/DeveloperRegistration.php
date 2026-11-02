<?php

namespace App\Service\Developer;

use App\Domain\Developer\Exception\DuplicateEmailException;
use App\Entity\Developer;
use App\Repository\DeveloperRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Creates developer accounts: single entry point for every account creation.
 */
final class DeveloperRegistration
{
    public function __construct(
        private readonly DeveloperRepository $developers,
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly McpTokenManager $mcpTokens,
    ) {
    }

    /**
     * @throws DuplicateEmailException   when the (normalized) email is already used
     * @throws ValidationFailedException when the email or name is invalid
     */
    public function register(
        string $email,
        string $name,
        #[\SensitiveParameter] string $plainPassword,
        ?string $avatar = null,
    ): Developer {
        $developer = new Developer($email, $name);

        if (null !== $this->developers->findOneByEmail($developer->getEmail())) {
            throw DuplicateEmailException::forEmail($developer->getEmail());
        }

        $developer->setAvatar($avatar);

        $violations = $this->validator->validate($developer);
        if (\count($violations) > 0) {
            throw new ValidationFailedException($developer, $violations);
        }

        $developer->setPassword($this->passwordHasher->hashPassword($developer, $plainPassword));
        $this->mcpTokens->assignNewToken($developer);

        try {
            $this->entityManager->persist($developer);
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $e) {
            // Concurrent registration with the same email, after the check above.
            throw DuplicateEmailException::forEmail($developer->getEmail(), $e);
        }

        return $developer;
    }
}
