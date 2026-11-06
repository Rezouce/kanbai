<?php

namespace App\Tests\Integration\ProjectManagement;

use App\Domain\Project\Exception\ProjectHasTasksException;
use App\Domain\Project\Exception\ProjectNameAlreadyUsedException;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Service\Project\ProjectManagement;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * TASK 020: project management use cases (App\Service\Project\ProjectManagement).
 * Every operation flushes; refused operations leave the database unchanged.
 *
 * Contract:
 * - find(int $id): ?Project -- archived projects too.
 * - list(bool $includeArchived = false): list<Project> -- active projects (all when
 *   $includeArchived), ordered by name.
 * - search(string $query): list<Project> -- autocomplete for new tasks: ACTIVE projects
 *   whose name contains $query (trimmed) case-insensitively, LIKE wildcards (% and _) taken
 *   literally, ordered by name, at most ProjectManagement::SEARCH_LIMIT (20) results.
 * - create(string $name, ?string $url = null): Project -- name trimmed, url trimmed and
 *   ''/null meaning "no URL".
 * - rename(Project $project, string $name): void -- name trimmed (archived projects too).
 * - changeUrl(Project $project, ?string $url): void -- null or '' clears the URL.
 * - delete(Project $project): void -- physical deletion, only if no task (archived ones
 *   included) references the project, else ProjectHasTasksException.
 * - archive(Project $project): void / reactivate(Project $project): void -- logical,
 *   allowed with or without tasks, idempotent, no cascade (tasks keep their project).
 * - Invalid name (blank, > 255 chars) or URL (not an absolute http(s) URL; intranet hosts without TLD are accepted, TASK 083): Symfony's
 *   ValidationFailedException, nothing changed.
 * - Project names are unique case-insensitively after trim, archived projects included:
 *   create/rename to a used name throws ProjectNameAlreadyUsedException (renaming a
 *   project to a different case of its own name is allowed). The database enforces it
 *   too with a unique index on LOWER(name).
 * - Exceptions live in App\Domain\Project\Exception\ and extend \DomainException.
 */
final class ProjectManagementTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private ProjectManagement $management;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->management = self::getContainer()->get(ProjectManagement::class);
    }

    // ---------------------------------------------------------------- create

    public function testCreatePersistsAnActiveProjectWithTrimmedNameAndUrl(): void
    {
        $project = $this->management->create('  Kanbai  ', '  https://kanbai.example.com  ');

        self::assertNotNull($project->getId());
        $reloaded = $this->reload($project);
        self::assertSame('Kanbai', $reloaded->getName());
        self::assertSame('https://kanbai.example.com', $reloaded->getUrl());
        self::assertFalse($reloaded->isArchived());
    }

    public function testCreateWithoutUrlOrWithAnEmptyUrlStoresNoUrl(): void
    {
        $withoutUrl = $this->management->create('Kanbai');
        $emptyUrl = $this->management->create('Website', '   ');

        self::assertNull($this->reload($withoutUrl)->getUrl());
        self::assertNull($this->reload($emptyUrl)->getUrl());
    }

    public function testCreateWithABlankNameIsRefused(): void
    {
        $this->expectRefusal(ValidationFailedException::class, fn () => $this->management->create('   '));

        self::assertSame(0, $this->countProjects());
    }

    public function testCreateWithAnInvalidUrlIsRefused(): void
    {
        $this->expectRefusal(ValidationFailedException::class, fn () => $this->management->create('Kanbai', 'javascript:alert(1)'));

        self::assertSame(0, $this->countProjects());
    }

    // ---------------------------------------------------------------- name uniqueness

    public function testCreatingAProjectWithAUsedNameIsRefusedWhateverTheCaseAndSpaces(): void
    {
        $this->management->create('Alpha');

        $this->expectRefusal(ProjectNameAlreadyUsedException::class, fn () => $this->management->create(' alpha '));

        self::assertSame(1, $this->countProjects());
    }

    public function testTheNameOfAnArchivedProjectCannotBeReused(): void
    {
        $archived = $this->management->create('Alpha');
        $this->management->archive($archived);

        $this->expectRefusal(ProjectNameAlreadyUsedException::class, fn () => $this->management->create('ALPHA'));

        self::assertSame(1, $this->countProjects());
    }

    public function testRenamingToTheNameOfAnotherProjectIsRefused(): void
    {
        $this->management->create('Alpha');
        $beta = $this->management->create('Beta');

        $this->expectRefusal(ProjectNameAlreadyUsedException::class, fn () => $this->management->rename($beta, '  ALPHA '));

        self::assertSame('Beta', $this->reload($beta)->getName());
    }

    public function testAProjectCanBeRenamedToADifferentCaseOfItsOwnName(): void
    {
        $project = $this->management->create('Alpha');

        $this->management->rename($project, 'ALPHA');

        self::assertSame('ALPHA', $this->reload($project)->getName());
    }

    public function testTheDatabaseRefusesTwoNamesDifferingOnlyByCase(): void
    {
        $this->insertProjectRow('Alpha');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->insertProjectRow('ALPHA');
    }

    // ---------------------------------------------------------------- rename / url

    public function testRenamePersistsTheTrimmedNameAndKeepsTheUrl(): void
    {
        $project = $this->management->create('Kanbai', 'https://kanbai.example.com');

        $this->management->rename($project, '  Kanbai v2  ');

        $reloaded = $this->reload($project);
        self::assertSame('Kanbai v2', $reloaded->getName());
        self::assertSame('https://kanbai.example.com', $reloaded->getUrl());
    }

    public function testRenameWithABlankNameIsRefused(): void
    {
        $project = $this->management->create('Kanbai');

        $this->expectRefusal(ValidationFailedException::class, fn () => $this->management->rename($project, '  '));

        self::assertSame('Kanbai', $this->reload($project)->getName());
    }

    public function testAnArchivedProjectCanBeRenamedAndStaysArchived(): void
    {
        $project = $this->management->create('Kanbai');
        $this->management->archive($project);

        $this->management->rename($project, 'Legacy Kanbai');

        $reloaded = $this->reload($project);
        self::assertSame('Legacy Kanbai', $reloaded->getName());
        self::assertTrue($reloaded->isArchived());
    }

    public function testChangeUrlReplacesAndClearsTheUrl(): void
    {
        $project = $this->management->create('Kanbai', 'https://first.example.com');

        $this->management->changeUrl($project, '  https://second.example.com  ');
        self::assertSame('https://second.example.com', $this->reload($project)->getUrl());

        $project = $this->reload($project);
        $this->management->changeUrl($project, null);
        self::assertNull($this->reload($project)->getUrl());

        $project = $this->reload($project);
        $this->management->changeUrl($project, 'https://third.example.com');
        $project = $this->reload($project);
        $this->management->changeUrl($project, '');
        self::assertNull($this->reload($project)->getUrl());
    }

    public function testChangeUrlWithAnInvalidUrlIsRefused(): void
    {
        $project = $this->management->create('Kanbai', 'https://kanbai.example.com');

        $this->expectRefusal(ValidationFailedException::class, fn () => $this->management->changeUrl($project, 'not a url'));

        self::assertSame('https://kanbai.example.com', $this->reload($project)->getUrl());
    }

    // ---------------------------------------------------------------- list / search

    public function testListReturnsActiveProjectsOrderedByNameOrAllWhenAsked(): void
    {
        $this->management->create('Charlie');
        $this->management->create('Alpha');
        $this->management->archive($this->management->create('Bravo'));

        self::assertSame(['Alpha', 'Charlie'], self::names($this->management->list()));
        self::assertSame(['Alpha', 'Bravo', 'Charlie'], self::names($this->management->list(true)));
    }

    public function testFindReturnsArchivedProjectsToo(): void
    {
        $project = $this->management->create('Legacy');
        $this->management->archive($project);
        $id = $project->getId();
        $this->entityManager->clear();

        self::assertSame('Legacy', $this->management->find($id)?->getName());
        self::assertNull($this->management->find(999999999));
    }

    public function testSearchReturnsActiveProjectsContainingTheQueryCaseInsensitivelyOrderedByName(): void
    {
        $this->management->create('Website');
        $this->management->create('Kanbai Mobile');
        $this->management->create('Old Kanbai');
        $this->management->create('KANBAI');
        $this->management->archive($this->management->create('Kanbai Legacy'));

        self::assertSame(['KANBAI', 'Kanbai Mobile', 'Old Kanbai'], self::names($this->management->search('kanb')));
        self::assertSame(['KANBAI', 'Kanbai Mobile', 'Old Kanbai'], self::names($this->management->search('  KANB ')));
        self::assertSame([], self::names($this->management->search('Legacy')));
        self::assertSame([], self::names($this->management->search('nothing')));
    }

    public function testSearchTakesLikeWildcardsLiterally(): void
    {
        $this->management->create('Alpha');
        $this->management->create('100% done');
        $this->management->create('snake_case');

        self::assertSame(['100% done'], self::names($this->management->search('%')));
        self::assertSame(['snake_case'], self::names($this->management->search('_')));
    }

    public function testSearchIsLimitedToTwentyProjects(): void
    {
        for ($i = 25; $i >= 1; --$i) {
            $this->management->create(\sprintf('Project %02d', $i));
        }

        $expected = array_map(static fn (int $i): string => \sprintf('Project %02d', $i), range(1, 20));
        self::assertSame(20, ProjectManagement::SEARCH_LIMIT);
        self::assertSame($expected, self::names($this->management->search('project')));
    }

    // ---------------------------------------------------------------- delete

    public function testAProjectWithoutTaskIsDeleted(): void
    {
        $project = $this->management->create('Kanbai');
        $id = $project->getId();

        $this->management->delete($project);

        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(Project::class, $id));
    }

    public function testAnArchivedProjectWithoutTaskIsDeleted(): void
    {
        $project = $this->management->create('Kanbai');
        $this->management->archive($project);
        $id = $project->getId();

        $this->management->delete($project);

        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(Project::class, $id));
    }

    public function testAProjectWithTasksCannotBeDeleted(): void
    {
        $project = $this->management->create('Kanbai');
        $task = $this->persistTask($project);

        $this->assertDeletionRefused($project);

        $reloadedTask = $this->entityManager->find(Task::class, $task->getId());
        self::assertNotNull($reloadedTask);
        self::assertSame($project->getId(), $reloadedTask->getProject()->getId());
    }

    public function testAnArchivedTaskStillPreventsTheDeletion(): void
    {
        $project = $this->management->create('Kanbai');
        $task = $this->persistTask($project);
        $task->archive();
        $this->entityManager->flush();

        $this->assertDeletionRefused($project);
    }

    // ---------------------------------------------------------------- archive / reactivate

    public function testAProjectWithTasksIsArchivedWithoutTouchingItsTasks(): void
    {
        $project = $this->management->create('Kanbai', 'https://kanbai.example.com');
        $first = $this->persistTask($project, 'First');
        $second = $this->persistTask($project, 'Second');

        $this->management->archive($project);

        $reloaded = $this->reload($project);
        self::assertTrue($reloaded->isArchived());
        self::assertSame('Kanbai', $reloaded->getName());
        self::assertSame('https://kanbai.example.com', $reloaded->getUrl());
        self::assertSame(2, $this->countTasks($project->getId()));
        foreach ([$first, $second] as $task) {
            $reloadedTask = $this->entityManager->find(Task::class, $task->getId());
            self::assertNotNull($reloadedTask);
            self::assertSame($project->getId(), $reloadedTask->getProject()->getId());
            self::assertFalse($reloadedTask->isArchived());
        }
    }

    public function testAProjectWithoutTaskCanBeArchived(): void
    {
        $project = $this->management->create('Kanbai');

        $this->management->archive($project);

        self::assertTrue($this->reload($project)->isArchived());
    }

    public function testArchivingIsIdempotent(): void
    {
        $project = $this->management->create('Kanbai');
        $this->management->archive($project);

        $this->management->archive($project);

        self::assertTrue($this->reload($project)->isArchived());
    }

    public function testReactivationMakesTheProjectActiveAndProposedAgain(): void
    {
        $project = $this->management->create('Kanbai');
        $this->persistTask($project);
        $this->management->archive($project);

        $this->management->reactivate($project);

        self::assertFalse($this->reload($project)->isArchived());
        self::assertSame(1, $this->countTasks($project->getId()));
        self::assertSame(['Kanbai'], self::names($this->management->search('kan')));
    }

    public function testReactivatingAnActiveProjectIsIdempotent(): void
    {
        $project = $this->management->create('Kanbai');

        $this->management->reactivate($project);

        self::assertFalse($this->reload($project)->isArchived());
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
            }
        }
    }

    private function assertDeletionRefused(Project $project): void
    {
        $id = $project->getId();

        $this->expectRefusal(ProjectHasTasksException::class, fn () => $this->management->delete($project));

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Project::class, $id);
        self::assertNotNull($reloaded, 'A refused deletion must keep the project.');
        self::assertSame('Kanbai', $reloaded->getName());
    }

    private function persistTask(Project $project, string $title = 'A task'): Task
    {
        $team = new Team('Project management team '.$title);
        $type = new TaskType('Project management type');
        $creator = new Developer(\sprintf('creator-%s@example.com', bin2hex(random_bytes(4))), 'Creator');
        $creator->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        foreach ([$team, $type, $creator] as $entity) {
            $this->entityManager->persist($entity);
        }

        $task = new Task($title, $project, $team, $type, $creator);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return $task;
    }

    private function insertProjectRow(string $name): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->connection->insert('project', [
            'name' => $name,
            'archived' => false,
            'created_at' => $now->format('Y-m-d H:i:s.uP'),
            'updated_at' => $now->format('Y-m-d H:i:s.uP'),
        ], ['archived' => ParameterType::BOOLEAN]);
    }

    private function reload(Project $project): Project
    {
        $id = $project->getId();
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Project::class, $id);
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    private function countProjects(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM project');
    }

    private function countTasks(?int $projectId): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM task WHERE project_id = ?', [$projectId]);
    }

    /**
     * @param list<Project> $projects
     *
     * @return list<string>
     */
    private static function names(array $projects): array
    {
        return array_map(static fn (Project $project): string => $project->getName(), $projects);
    }
}
