<?php

namespace App\Service\Developer;

use App\Domain\Developer\Exception\CannotDeactivateSelfException;
use App\Entity\Developer;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Account deactivation / reactivation use cases (API and, later, MCP). Every operation
 * flushes and is idempotent.
 *
 * Only the "active" flag changes: name, email, avatar, MCP token, team memberships,
 * task assignments and approvals are kept. A deactivated developer cannot log in
 * (App\Security\DeveloperUserChecker), loses their open sessions on their next request
 * (Developer::isEqualTo()) and their MCP token stops authenticating
 * (McpTokenManager::findActiveDeveloperByToken()); reactivation restores the MCP token
 * (the same one) but not the sessions: deactivation increments the session version, so the
 * sessions opened before stay closed and a new login is needed.
 */
final class AccountActivation
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws CannotDeactivateSelfException when $target is $actor; nothing changes
     */
    public function deactivate(Developer $target, Developer $actor): void
    {
        if ($target === $actor || (null !== $target->getId() && $target->getId() === $actor->getId())) {
            throw CannotDeactivateSelfException::create();
        }

        $managed = $this->managed($target);
        if (!$managed->isActive()) {
            $target->deactivate();

            return;
        }

        $managed->deactivate();
        $target->deactivate();
        $this->entityManager->flush();
    }

    public function reactivate(Developer $target, Developer $actor): void
    {
        $managed = $this->managed($target);
        if ($managed->isActive()) {
            $target->activate();

            return;
        }

        $managed->activate();
        $target->activate();
        $this->entityManager->flush();
    }

    /**
     * The instance tracked by the EntityManager: $developer itself, or its reloaded copy when
     * it was detached (e.g. after EntityManager::clear()), so the change is always flushed.
     */
    private function managed(Developer $developer): Developer
    {
        if ($this->entityManager->contains($developer) || null === $developer->getId()) {
            return $developer;
        }

        return $this->entityManager->find(Developer::class, $developer->getId())
            ?? throw new \InvalidArgumentException(\sprintf('Developer #%d does not exist.', $developer->getId()));
    }
}
