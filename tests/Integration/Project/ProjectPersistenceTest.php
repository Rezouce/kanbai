<?php

namespace App\Tests\Integration\Project;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Entity\Project;
use App\Repository\ProjectRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ProjectPersistenceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    private function persistProject(string $name, ?string $url = null): Project
    {
        $project = new Project($name, $url);
        $this->entityManager->persist($project);
        $this->entityManager->flush();

        return $project;
    }

    private function reload(int $id): Project
    {
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Project::class, $id);
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    public function testIdIsGeneratedOnPersistAndUnique(): void
    {
        $first = $this->persistProject('Kanbai');
        $second = $this->persistProject('Other');

        self::assertIsInt($first->getId());
        self::assertGreaterThan(0, $first->getId());
        self::assertIsInt($second->getId());
        self::assertNotSame($first->getId(), $second->getId());
    }

    public function testNameAndUrlArePersisted(): void
    {
        $id = $this->persistProject('Kanbai', 'https://kanbai.example.com')->getId();

        $reloaded = $this->reload($id);

        self::assertSame('Kanbai', $reloaded->getName());
        self::assertSame('https://kanbai.example.com', $reloaded->getUrl());
        self::assertFalse($reloaded->isArchived());
    }

    public function testProjectWithoutUrlIsPersistedWithNullUrl(): void
    {
        $id = $this->persistProject('Kanbai')->getId();

        self::assertNull($this->reload($id)->getUrl());
    }

    public function testRenameAndUrlChangeArePersisted(): void
    {
        $project = $this->persistProject('Kanbai', 'https://first.example.com');
        $id = $project->getId();

        $project->rename('Kanbai v2');
        $project->setUrl('https://second.example.com');
        $this->entityManager->flush();

        $reloaded = $this->reload($id);
        self::assertSame('Kanbai v2', $reloaded->getName());
        self::assertSame('https://second.example.com', $reloaded->getUrl());

        $reloaded->setUrl(null);
        $this->entityManager->flush();

        self::assertNull($this->reload($id)->getUrl());
    }

    public function testArchiveAndReactivateArePersisted(): void
    {
        $project = $this->persistProject('Kanbai');
        $id = $project->getId();

        $project->archive();
        $this->entityManager->flush();

        $reloaded = $this->reload($id);
        self::assertTrue($reloaded->isArchived());

        $reloaded->reactivate();
        $this->entityManager->flush();

        self::assertFalse($this->reload($id)->isArchived());
    }

    public function testTimestampsArePersistedAndUpdatedAtChangesOnUpdate(): void
    {
        $project = $this->persistProject('Kanbai');
        $id = $project->getId();
        $createdAt = $project->getCreatedAt();
        $initialUpdatedAt = $project->getUpdatedAt();

        usleep(10_000);

        $project->rename('Kanbai v2');
        $this->entityManager->flush();

        $reloaded = $this->reload($id);
        self::assertEquals($createdAt, $reloaded->getCreatedAt());
        self::assertGreaterThan($initialUpdatedAt, $reloaded->getUpdatedAt());
    }

    public function testRepositoryIsTheProjectRepository(): void
    {
        self::assertInstanceOf(ProjectRepository::class, $this->entityManager->getRepository(Project::class));
    }

    public function testFindActiveExcludesArchivedProjectsAndOrdersByName(): void
    {
        $this->persistProject('Charlie');
        $this->persistProject('Alpha');
        $archived = $this->persistProject('Archived');
        $archived->archive();
        $this->persistProject('Bravo');
        $this->entityManager->flush();
        $this->entityManager->clear();

        /** @var ProjectRepository $repository */
        $repository = $this->entityManager->getRepository(Project::class);
        $active = $repository->findActive();

        self::assertContainsOnlyInstancesOf(Project::class, $active);
        self::assertSame(
            ['Alpha', 'Bravo', 'Charlie'],
            array_map(static fn (Project $project): string => $project->getName(), $active),
        );
    }

    public function testFindActiveIncludesAReactivatedProject(): void
    {
        $project = $this->persistProject('Kanbai');
        $project->archive();
        $this->entityManager->flush();

        /** @var ProjectRepository $repository */
        $repository = $this->entityManager->getRepository(Project::class);
        self::assertSame([], $repository->findActive());

        $project->reactivate();
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(['Kanbai'], array_map(
            static fn (Project $p): string => $p->getName(),
            $repository->findActive(),
        ));
    }

    public function testProjectMappingContainsOnlyItsOwnFields(): void
    {
        $metadata = $this->entityManager->getClassMetadata(Project::class);

        self::assertSame('project', $metadata->getTableName());

        $fields = $metadata->getFieldNames();
        sort($fields);
        self::assertSame(['archived', 'createdAt', 'id', 'name', 'updatedAt', 'url'], $fields);

        self::assertFalse($metadata->isNullable('name'));
        self::assertTrue($metadata->isNullable('url'));
        self::assertFalse($metadata->isNullable('archived'));
        self::assertSame(UtcDateTimeImmutableMicroType::NAME, $metadata->getTypeOfField('createdAt'));
        self::assertSame(UtcDateTimeImmutableMicroType::NAME, $metadata->getTypeOfField('updatedAt'));
    }

    public function testProjectIsIndependentOfTeams(): void
    {
        $metadata = $this->entityManager->getClassMetadata(Project::class);

        foreach ($metadata->getAssociationNames() as $association) {
            $target = $metadata->getAssociationTargetClass($association);
            self::assertDoesNotMatchRegularExpression(
                '/(^|\\\\)Team[A-Za-z]*$/',
                $target,
                sprintf('Project must not be associated with teams (association "%s" targets %s).', $association, $target),
            );
            self::assertDoesNotMatchRegularExpression('/team/i', $association);
        }
    }
}
