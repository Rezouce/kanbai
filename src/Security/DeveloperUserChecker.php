<?php

namespace App\Security;

use App\Entity\Developer;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Refuses deactivated developers.
 *
 * The check runs after the password was verified (checkPostAuth): a wrong password
 * on a deactivated account gets the generic "invalid credentials" error, and only
 * someone who proved ownership of the account learns that it is deactivated.
 */
final class DeveloperUserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
    }

    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
        if ($user instanceof Developer && !$user->isActive()) {
            throw new CustomUserMessageAccountStatusException('This account has been deactivated.');
        }
    }
}