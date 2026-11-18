<?php

namespace App\Tests\Functional\Concurrency;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Event\PreFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Deterministic simulation of a concurrent request (TASK 075), without threads nor timing.
 *
 * The client of the functional tests keeps its kernel between requests (disableReboot()), so a
 * Doctrine listener registered by the test runs inside the request under test. It fires once and
 * runs plain SQL on the connection, behind the back of the EntityManager, to stand for another
 * request that committed in between:
 *
 * - afterLoad(): right after the request hydrated the given entity (typically the controller's
 *   find(), before the service takes its locks). This is the state of a request that read the
 *   row, then waited for a lock while another request committed a change (or deleted the row).
 *   The EntityManager must not hold the entity yet (it is cleared at the start of each request
 *   but the first; clear it explicitly otherwise), so that the read really hydrates it.
 * - afterLockedLoad(): like afterLoad(), but only for a load made inside a transaction (typically
 *   the reload of the row under its lock, FOR UPDATE): stands for a request that committed just
 *   before the lock was granted, after the checks the request made beforehand.
 * - beforeInsertFlush(): right before the request flushes a new entity of the given class (its
 *   own checks are done): stands for a concurrent write that only the database constraints can
 *   detect.
 *
 * fired() tells whether the change happened, so that a test never passes without exercising the race.
 */
final class ConcurrentCommit
{
    private bool $fired = false;

    /**
     * @param \Closure(Connection): void $change
     */
    private function __construct(
        private readonly string $event,
        private readonly string $class,
        private readonly ?int $id,
        private readonly \Closure $change,
        private readonly ?int $outerNestingLevel = null,
    ) {
    }

    /**
     * @param class-string               $class
     * @param \Closure(Connection): void $change
     */
    public static function afterLoad(EntityManagerInterface $entityManager, string $class, int $id, \Closure $change): self
    {
        $hook = new self(Events::postLoad, $class, $id, $change);
        $entityManager->getEventManager()->addEventListener([Events::postLoad], $hook);

        return $hook;
    }

    /**
     * @param class-string               $class
     * @param \Closure(Connection): void $change
     */
    public static function afterLockedLoad(EntityManagerInterface $entityManager, string $class, int $id, \Closure $change): self
    {
        // Transaction nesting level of the test itself (DAMA wraps each test in a transaction).
        $hook = new self(Events::postLoad, $class, $id, $change, $entityManager->getConnection()->getTransactionNestingLevel());
        $entityManager->getEventManager()->addEventListener([Events::postLoad], $hook);

        return $hook;
    }

    /**
     * @param class-string               $class
     * @param \Closure(Connection): void $change
     */
    public static function beforeInsertFlush(EntityManagerInterface $entityManager, string $class, \Closure $change): self
    {
        $hook = new self(Events::preFlush, $class, null, $change);
        $entityManager->getEventManager()->addEventListener([Events::preFlush], $hook);

        return $hook;
    }

    public function postLoad(PostLoadEventArgs $args): void
    {
        $entity = $args->getObject();
        if ($this->fired || Events::postLoad !== $this->event || !$entity instanceof $this->class) {
            return;
        }
        if (!method_exists($entity, 'getId') || $entity->getId() !== $this->id) {
            return;
        }
        $connection = $args->getObjectManager()->getConnection();
        if (null !== $this->outerNestingLevel && $connection->getTransactionNestingLevel() <= $this->outerNestingLevel) {
            return;
        }

        $this->fire($connection);
    }

    public function preFlush(PreFlushEventArgs $args): void
    {
        if ($this->fired || Events::preFlush !== $this->event) {
            return;
        }

        $entityManager = $args->getObjectManager();
        foreach ($entityManager->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof $this->class) {
                $this->fire($entityManager->getConnection());

                return;
            }
        }
    }

    public function fired(): bool
    {
        return $this->fired;
    }

    private function fire(Connection $connection): void
    {
        $this->fired = true;
        ($this->change)($connection);
    }
}
