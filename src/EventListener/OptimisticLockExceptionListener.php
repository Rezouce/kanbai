<?php

namespace App\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * TASK 153: a write detected as concurrent by the version of a task (#[ORM\Version]) and not handled by a
 * service (type reassignment, attachment replacement...) is an explicit 409 and not a 500. The transaction is
 * rolled back by then; the closed EntityManager is reset so that the process stays usable.
 *
 * Priority 0: before the framework's ErrorListener (-128) renders the generic error.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: 0)]
final readonly class OptimisticLockExceptionListener
{
    public function __construct(private ManagerRegistry $registry)
    {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        if (!str_starts_with($event->getRequest()->getPathInfo(), '/api/') || !$this->isOptimisticLock($event->getThrowable())) {
            return;
        }

        foreach ($this->registry->getManagers() as $name => $manager) {
            if ($manager instanceof EntityManagerInterface && !$manager->isOpen()) {
                $this->registry->resetManager($name);
            }
        }

        $event->setResponse(new JsonResponse([
            'error' => 'The data was modified by another request in the meantime: reload it and retry.',
            'code' => 'concurrent_modification',
        ], Response::HTTP_CONFLICT));
    }

    private function isOptimisticLock(?\Throwable $throwable): bool
    {
        for (; null !== $throwable; $throwable = $throwable->getPrevious()) {
            if ($throwable instanceof OptimisticLockException) {
                return true;
            }
        }

        return false;
    }
}
