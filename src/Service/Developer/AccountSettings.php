<?php

namespace App\Service\Developer;

use App\Dto\AccountSettingsView;
use App\Entity\Developer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Account settings of a developer: name and avatar are editable; email and MCP token
 * are read-only (shown by settings(), never changed here).
 */
final class AccountSettings
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
        private readonly AvatarStorage $avatars,
        private readonly McpTokenManager $mcpTokens,
        private readonly DeveloperViewFactory $views,
    ) {
    }

    /**
     * @throws ValidationFailedException when the (trimmed) name is invalid; nothing is changed
     */
    public function rename(Developer $developer, string $name): void
    {
        $previous = $developer->getName();
        $developer->setName(trim($name));

        $violations = $this->validator->validate($developer);
        if (\count($violations) > 0) {
            $developer->setName($previous);

            throw new ValidationFailedException($developer, $violations);
        }

        $this->entityManager->flush();
    }

    /**
     * Stores the new avatar, saves its reference, then deletes the previous file (only
     * once the flush succeeded; if it fails, the new file is deleted instead).
     *
     * @throws ValidationFailedException when the file is not an image; nothing is changed
     */
    public function replaceAvatar(Developer $developer, \SplFileInfo $file): void
    {
        $newReference = $this->avatars->store($file);
        $oldReference = $developer->getAvatar();

        try {
            $developer->setAvatar($newReference);
            $this->entityManager->flush();
        } catch (\Throwable $exception) {
            $developer->setAvatar($oldReference);
            $this->avatars->delete($newReference);

            throw $exception;
        }

        if (null !== $oldReference) {
            $this->avatars->delete($oldReference);
        }
    }

    public function settings(Developer $developer): AccountSettingsView
    {
        return AccountSettingsView::fromView($this->views->create($developer), $this->mcpTokens->reveal($developer));
    }
}
