<?php

namespace App\Tests\Integration\TaskType;

use App\Entity\TaskType;
use App\Repository\TaskTypeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TaskTypePersistenceTest extends KernelTestCase
{
    /** Types preloaded by the migrations (TASK 005). */
    private const PRELOADED_TYPES = [
        'Feature development',
        'Bugfix',
        'Technical debt',
        'Documentation',
        'Domain support',
        'Technical support',
        'Migration',
        'Deployment',
    ];

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    private function persistType(string $name): TaskType
    {
        $type = new TaskType($name);
        $this->entityManager->persist($type);
        $this->entityManager->flush();

        return $type;
    }

    private function reloadType(int $id): TaskType
    {
        $this->entityManager->clear();
        $type = $this->entityManager->find(TaskType::class, $id);
        self::assertNotNull($type);

        return $type;
    }

    private function taskTypeRepository(): TaskTypeRepository
    {
        $repository = $this->entityManager->getRepository(TaskType::class);
        self::assertInstanceOf(TaskTypeRepository::class, $repository);

        return $repository;
    }

    /**
     * @param iterable<TaskType> $types
     *
     * @return list<string> names, in the given order
     */
    private static function names(iterable $types): array
    {
        $names = [];
        foreach ($types as $type) {
            $names[] = $type->getName();
        }

        return $names;
    }

    public function testPreloadedTypesExistAndAreNotDeleted(): void
    {
        foreach (self::PRELOADED_TYPES as $name) {
            $types = $this->taskTypeRepository()->findBy(['name' => $name]);

            self::assertCount(1, $types, \sprintf('Preloaded type "%s" must exist exactly once.', $name));
            self::assertIsInt($types[0]->getId());
            self::assertFalse($types[0]->isDeleted(), \sprintf('Preloaded type "%s" must not be deleted.', $name));
        }
    }

    public function testIdIsGeneratedAndNameIsPersisted(): void
    {
        $type = $this->persistType('Security review');

        self::assertIsInt($type->getId());
        self::assertGreaterThan(0, $type->getId());

        $reloaded = $this->reloadType($type->getId());
        self::assertSame('Security review', $reloaded->getName());
        self::assertFalse($reloaded->isDeleted());
        self::assertNull($reloaded->getDeletedAt());
    }

    public function testTheListIsExtensible(): void
    {
        $this->persistType('Security review');
        $this->entityManager->clear();

        $names = self::names($this->taskTypeRepository()->findActive());

        self::assertContains('Security review', $names);
        foreach (self::PRELOADED_TYPES as $name) {
            self::assertContains($name, $names);
        }
    }

    public function testRenameIsPersistedAndRefreshesUpdatedAt(): void
    {
        $type = $this->persistType('Security review');
        $id = $type->getId();
        $createdAt = $type->getCreatedAt();
        $initialUpdatedAt = $type->getUpdatedAt();

        usleep(10_000);

        $type->rename('Security audit');
        $this->entityManager->flush();

        $reloaded = $this->reloadType($id);
        self::assertSame('Security audit', $reloaded->getName());
        self::assertEquals($createdAt, $reloaded->getCreatedAt());
        self::assertGreaterThan($initialUpdatedAt, $reloaded->getUpdatedAt());
        self::assertSame('UTC', $reloaded->getUpdatedAt()->getTimezone()->getName());
    }

    public function testPreloadedTypeCanBeRenamed(): void
    {
        $bugfix = $this->taskTypeRepository()->findOneBy(['name' => 'Bugfix']);
        self::assertNotNull($bugfix);
        $id = $bugfix->getId();

        $bugfix->rename('Bug fixing');
        $this->entityManager->flush();

        self::assertSame('Bug fixing', $this->reloadType($id)->getName());
    }

    public function testSoftDeleteIsPersistedAndKeepsTheRow(): void
    {
        $type = $this->persistType('Security review');
        $id = $type->getId();

        $type->markAsDeleted();
        $this->entityManager->flush();

        $reloaded = $this->reloadType($id);
        self::assertTrue($reloaded->isDeleted());
        self::assertNotNull($reloaded->getDeletedAt());
        self::assertSame('UTC', $reloaded->getDeletedAt()->getTimezone()->getName());
        self::assertEquals($type->getDeletedAt(), $reloaded->getDeletedAt());
        self::assertSame('Security review', $reloaded->getName());
    }

    public function testFindActiveExcludesSoftDeletedTypesAndIsOrderedByName(): void
    {
        $this->persistType('Zzz kept');
        $deleted = $this->persistType('Zzz deleted');
        $deleted->markAsDeleted();
        $this->entityManager->flush();
        $this->entityManager->clear();

        $active = $this->taskTypeRepository()->findActive();
        $names = self::names($active);

        self::assertContains('Zzz kept', $names);
        self::assertNotContains('Zzz deleted', $names);
        foreach ($active as $type) {
            self::assertFalse($type->isDeleted());
        }

        $sorted = $names;
        sort($sorted, \SORT_STRING);
        self::assertSame($sorted, $names);
    }
}
