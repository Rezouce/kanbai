<?php

namespace App\Tests\Integration\TaskTypeManagement;

use App\Domain\TaskType\Exception\TaskTypeNameAlreadyUsedException;
use App\Entity\TaskType;
use App\Service\TaskType\TaskTypeDeletion;
use App\Service\TaskType\TaskTypeManagement;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * TASK 021: global task type use cases (App\Service\TaskType\TaskTypeManagement).
 * Every operation flushes; refused operations leave the database unchanged.
 * Deletion stays in the existing App\Service\TaskType\TaskTypeDeletion (soft delete).
 *
 * Contract:
 * - list(): list<TaskType> -- non-deleted types, ordered by name.
 * - find(int $id): ?TaskType -- null for unknown AND soft-deleted types.
 * - create(string $name): TaskType -- name trimmed.
 * - rename(TaskType $taskType, string $name): void -- name trimmed.
 * - Invalid name (blank, > 255 chars): Symfony's ValidationFailedException, nothing changed.
 * - Names are unique case-insensitively after trim among NON-deleted types: create/rename
 *   to a used name throws App\Domain\TaskType\Exception\TaskTypeNameAlreadyUsedException
 *   (extends \DomainException); renaming a type to a different case of its own name is
 *   allowed; names of soft-deleted types can be reused.
 * - The rule is enforced by the service only: no database unique index (entities created
 *   directly, e.g. new TaskType('Bugfix') in older tests, must keep working).
 */
final class TaskTypeManagementTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private TaskTypeManagement $management;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->management = self::getContainer()->get(TaskTypeManagement::class);
    }

    // ---------------------------------------------------------------- create

    public function testCreatePersistsANonDeletedTypeWithATrimmedName(): void
    {
        $count = $this->countTypes();

        $type = $this->management->create('  Security review  ');

        self::assertNotNull($type->getId());
        self::assertSame($count + 1, $this->countTypes());
        $reloaded = $this->reload($type);
        self::assertSame('Security review', $reloaded->getName());
        self::assertFalse($reloaded->isDeleted());
    }

    public function testCreateWithAnInvalidNameIsRefused(): void
    {
        $count = $this->countTypes();

        foreach (['', '   ', str_repeat('a', 256)] as $name) {
            $this->expectRefusal(ValidationFailedException::class, fn () => $this->management->create($name));
        }

        self::assertSame($count, $this->countTypes());
    }

    // ---------------------------------------------------------------- name uniqueness

    public function testCreatingATypeWithAUsedNameIsRefusedWhateverTheCaseAndSpaces(): void
    {
        $this->management->create('Security review');
        $count = $this->countTypes();

        $this->expectRefusal(TaskTypeNameAlreadyUsedException::class, fn () => $this->management->create(' SECURITY review '));

        self::assertSame($count, $this->countTypes());
    }

    public function testSeededTypeNamesAreTaken(): void
    {
        $count = $this->countTypes();

        $this->expectRefusal(TaskTypeNameAlreadyUsedException::class, fn () => $this->management->create('bugfix'));

        self::assertSame($count, $this->countTypes());
    }

    public function testTheNameOfADeletedTypeCanBeReused(): void
    {
        $deleted = $this->management->create('Legacy review');
        $this->deletion()->delete($deleted);

        $type = $this->management->create('LEGACY REVIEW');

        self::assertNotSame($deleted->getId(), $type->getId());
        self::assertSame('LEGACY REVIEW', $this->reload($type)->getName());
        self::assertTrue($this->reload($deleted)->isDeleted());
    }

    public function testRenamingToTheNameOfAnotherTypeIsRefused(): void
    {
        $this->management->create('Performance');
        $type = $this->management->create('Security review');

        $this->expectRefusal(TaskTypeNameAlreadyUsedException::class, fn () => $this->management->rename($type, '  performance '));

        self::assertSame('Security review', $this->reload($type)->getName());
    }

    public function testATypeCanBeRenamedToADifferentCaseOfItsOwnName(): void
    {
        $type = $this->management->create('Security review');

        $this->management->rename($type, 'SECURITY REVIEW');

        self::assertSame('SECURITY REVIEW', $this->reload($type)->getName());
    }

    public function testATypeCanBeRenamedToTheNameOfADeletedType(): void
    {
        $this->deletion()->delete($this->management->create('Legacy review'));
        $type = $this->management->create('Security review');

        $this->management->rename($type, 'legacy review');

        self::assertSame('legacy review', $this->reload($type)->getName());
    }

    public function testUniquenessIsNotADatabaseConstraint(): void
    {
        // Older tests create types directly; only the service enforces the rule.
        $duplicate = new TaskType('Bugfix');
        $this->entityManager->persist($duplicate);
        $this->entityManager->flush();

        self::assertSame(2, (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM task_type WHERE LOWER(name) = 'bugfix' AND deleted_at IS NULL",
        ));
    }

    // ---------------------------------------------------------------- rename

    public function testRenamePersistsTheTrimmedName(): void
    {
        $type = $this->management->create('Security review');

        $this->management->rename($type, '  Security audit  ');

        self::assertSame('Security audit', $this->reload($type)->getName());
    }

    public function testRenameWithAnInvalidNameIsRefused(): void
    {
        $type = $this->management->create('Security review');

        foreach (['', '  ', str_repeat('a', 256)] as $name) {
            $this->expectRefusal(ValidationFailedException::class, fn () => $this->management->rename($type, $name));
        }

        self::assertSame('Security review', $this->reload($type)->getName());
    }

    // ---------------------------------------------------------------- list / find

    public function testListReturnsNonDeletedTypesOrderedByName(): void
    {
        $zulu = $this->management->create('Zulu review');
        $alpha = $this->management->create('Aaa review');
        $deleted = $this->management->create('Mmm legacy');
        $this->deletion()->delete($deleted);

        $types = $this->management->list();

        $ids = array_map(static fn (TaskType $type): ?int => $type->getId(), $types);
        $expected = array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT id FROM task_type WHERE deleted_at IS NULL ORDER BY name, id',
        ));
        self::assertSame($expected, $ids);
        self::assertContains($alpha->getId(), $ids);
        self::assertContains($zulu->getId(), $ids);
        self::assertNotContains($deleted->getId(), $ids);
        foreach ($types as $type) {
            self::assertFalse($type->isDeleted());
        }
    }

    public function testFindReturnsNonDeletedTypesOnly(): void
    {
        $type = $this->management->create('Security review');
        $deleted = $this->management->create('Legacy review');
        $this->deletion()->delete($deleted);
        $this->entityManager->clear();

        self::assertSame('Security review', $this->management->find($type->getId())?->getName());
        self::assertNull($this->management->find($deleted->getId()));
        self::assertNull($this->management->find(999999999));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param class-string<\Throwable> $expected
     */
    private function expectRefusal(string $expected, callable $operation): void
    {
        try {
            $operation();
            self::fail(\sprintf('The operation must be refused with %s.', $expected));
        } catch (\Throwable $exception) {
            self::assertInstanceOf($expected, $exception);
            if (str_starts_with($expected, 'App\\Domain\\')) {
                self::assertInstanceOf(\DomainException::class, $exception);
                self::assertNotSame('', trim($exception->getMessage()));
            }
        }
    }

    private function deletion(): TaskTypeDeletion
    {
        return self::getContainer()->get(TaskTypeDeletion::class);
    }

    private function reload(TaskType $type): TaskType
    {
        $id = $type->getId();
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(TaskType::class, $id);
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    private function countTypes(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM task_type');
    }
}
