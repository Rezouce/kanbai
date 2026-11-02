<?php

namespace App\Service\Project;

use Symfony\Component\Lock\LockFactory;

/**
 * The symfony/lock lock on a lowercased project name, shared by every writer of project
 * names (ProjectManagement, and TaskCreation when it creates a project by name), so that
 * the "is this name used?" check and the write are serialized per name.
 *
 * The operation must commit its write before returning: the lock is released right after.
 */
final class ProjectNameLock
{
    public function __construct(
        private readonly LockFactory $lockFactory,
    ) {
    }

    /**
     * @template T
     *
     * @param \Closure(): T $operation
     *
     * @return T
     */
    public function run(string $name, \Closure $operation): mixed
    {
        $lock = $this->lockFactory->createLock('project-name-'.hash('sha256', mb_strtolower($name)));
        $lock->acquire(true);

        try {
            return $operation();
        } finally {
            $lock->release();
        }
    }
}
