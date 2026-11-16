<?php

namespace App\Tests\Functional\TaskTypeManagement;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Service\TaskType\TaskTypeDeletion;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 021: global task type management API. Any authenticated developer may do everything;
 * anonymous calls get the JSON 401 of the firewall. Unknown AND soft-deleted ids: 404 {"error"}
 * (the catalogue no longer has deleted types; sprint histories keep them through
 * SprintOccurrence::getTypeAtEntry()).
 *
 * Type JSON: {"id": int, "name": string}.
 *
 * - GET    /api/task-types            -> 200, non-deleted types ordered by name (the 8 seeded
 *                                        types included).
 * - GET    /api/task-types/{id}       -> 200; 404 when soft-deleted.
 * - POST   /api/task-types {"name"}   -> 201 (trimmed name); 422 blank/missing/> 255 chars;
 *                                        409 {"error"} name already used.
 * - PATCH  /api/task-types/{id} {"name"} -> 200 (trimmed); 422 as above (nothing changed);
 *                                        409 {"error"} name used by another type; 404 when
 *                                        soft-deleted.
 * - DELETE /api/task-types/{id}       -> 204 soft delete (row kept, isDeleted()); a type still
 *                                        associated with teams (archived ones included) but
 *                                        used by no task is dissociated from all of them in the
 *                                        same transaction (TASK 169); 409 {"error"} while used
 *                                        by any task, archived included (message contains
 *                                        "reassign"), associations kept. Definitive: no restore.
 *
 * Names are unique case-insensitively after trim among NON-deleted types (checked by the
 * service, not by a database index); the name of a soft-deleted type can be reused.
 */
final class TaskTypeApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    // ---------------------------------------------------------------- authentication

    /**
     * @param array<string, mixed>|null $payload
     */
    #[DataProvider('routes')]
    public function testAnonymousCallsAreRejected(string $method, string $path, ?array $payload): void
    {
        $type = $this->persistType('Security review');
        $count = $this->countTypes();
        $url = str_replace('{id}', (string) $type->getId(), $path);

        if (null === $payload) {
            $this->client->request($method, $url);
        } else {
            $this->client->jsonRequest($method, $url, $payload);
        }

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());

        $reloaded = $this->findType($type->getId());
        self::assertNotNull($reloaded);
        self::assertSame('Security review', $reloaded->getName());
        self::assertFalse($reloaded->isDeleted());
        self::assertSame($count, $this->countTypes());
    }

    /**
     * @return iterable<string, array{string, string, ?array<string, mixed>}>
     */
    public static function routes(): iterable
    {
        yield 'list' => ['GET', '/api/task-types', null];
        yield 'show' => ['GET', '/api/task-types/{id}', null];
        yield 'create' => ['POST', '/api/task-types', ['name' => 'Performance']];
        yield 'rename' => ['PATCH', '/api/task-types/{id}', ['name' => 'Performance']];
        yield 'delete' => ['DELETE', '/api/task-types/{id}', null];
    }

    // ---------------------------------------------------------------- list / show

    public function testListReturnsNonDeletedTypesOrderedByName(): void
    {
        $zulu = $this->persistType('Zulu review');
        $alpha = $this->persistType('Aaa review');
        $deleted = $this->persistDeletedType('Mmm legacy');
        $this->loginAsAnyDeveloper();

        $this->client->request('GET', '/api/task-types');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->responseJson();

        $expected = array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'name' => $row['name']],
            static::getContainer()->get(Connection::class)->fetchAllAssociative(
                'SELECT id, name FROM task_type WHERE deleted_at IS NULL ORDER BY name, id',
            ),
        );
        self::assertSame($expected, $json);

        self::assertContains(['id' => $alpha->getId(), 'name' => 'Aaa review'], $json);
        self::assertContains(['id' => $zulu->getId(), 'name' => 'Zulu review'], $json);
        self::assertNotContains($deleted->getId(), array_column($json, 'id'));
        self::assertContains('Bugfix', array_column($json, 'name'));
        self::assertContains('Feature development', array_column($json, 'name'));
    }

    public function testShowReturnsAType(): void
    {
        $type = $this->persistType('Security review');
        $this->loginAsAnyDeveloper();

        $this->client->request('GET', '/api/task-types/'.$type->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['id' => $type->getId(), 'name' => 'Security review'], $this->responseJson());
    }

    public function testUnknownTypeIsNotFound(): void
    {
        $this->loginAsAnyDeveloper();

        foreach ([
            ['GET', null],
            ['PATCH', ['name' => 'Performance']],
            ['DELETE', null],
        ] as [$method, $payload]) {
            $this->request($method, '/api/task-types/999999999', $payload);

            self::assertResponseStatusCodeSame(404, $method);
            self::assertArrayHasKey('error', $this->responseJson(), $method);
        }
    }

    public function testASoftDeletedTypeIsNotFoundAndStaysDeleted(): void
    {
        $type = $this->persistDeletedType('Legacy review');
        $this->loginAsAnyDeveloper();

        foreach ([
            ['GET', null],
            ['PATCH', ['name' => 'Revived review']],
            ['DELETE', null],
        ] as [$method, $payload]) {
            $this->request($method, '/api/task-types/'.$type->getId(), $payload);

            self::assertResponseStatusCodeSame(404, $method);
            self::assertArrayHasKey('error', $this->responseJson(), $method);
        }

        $reloaded = $this->findType($type->getId());
        self::assertNotNull($reloaded);
        self::assertSame('Legacy review', $reloaded->getName());
        self::assertTrue($reloaded->isDeleted());
    }

    // ---------------------------------------------------------------- create

    public function testAnyDeveloperCreatesAType(): void
    {
        $this->loginAsAnyDeveloper();
        $count = $this->countTypes();

        $this->client->jsonRequest('POST', '/api/task-types', ['name' => '  Security review  ']);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->responseJson();
        self::assertIsInt($json['id']);
        self::assertSame(['id' => $json['id'], 'name' => 'Security review'], $json);
        self::assertSame($count + 1, $this->countTypes());

        $type = $this->findType($json['id']);
        self::assertNotNull($type);
        self::assertSame('Security review', $type->getName());
        self::assertFalse($type->isDeleted());

        $this->client->request('GET', '/api/task-types');
        self::assertContains(['id' => $json['id'], 'name' => 'Security review'], $this->responseJson());
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidPayloads')]
    public function testCreationWithAnInvalidPayloadIsRejected(array $payload): void
    {
        $this->loginAsAnyDeveloper();
        $count = $this->countTypes();

        $this->client->jsonRequest('POST', '/api/task-types', $payload);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($count, $this->countTypes());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidPayloads(): iterable
    {
        yield 'empty name' => [['name' => '']];
        yield 'whitespace name' => [['name' => '   ']];
        yield 'missing name' => [[]];
        yield 'too long name' => [['name' => str_repeat('a', 256)]];
    }

    public function testANameOf255CharactersIsAccepted(): void
    {
        $this->loginAsAnyDeveloper();
        $name = str_repeat('a', 255);

        $this->client->jsonRequest('POST', '/api/task-types', ['name' => $name]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame($name, $this->responseJson()['name']);
    }

    #[DataProvider('usedNames')]
    public function testCreatingATypeWithAUsedNameIsAConflict(string $name): void
    {
        $this->persistType('Security review');
        $this->loginAsAnyDeveloper();
        $count = $this->countTypes();

        $this->client->jsonRequest('POST', '/api/task-types', ['name' => $name]);

        $this->assertConflict();
        self::assertSame($count, $this->countTypes());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function usedNames(): iterable
    {
        yield 'same name' => ['Security review'];
        yield 'other case and spaces' => ['  SECURITY Review '];
        yield 'seeded type' => ['Bugfix'];
        yield 'seeded type, other case' => [' bugFIX '];
    }

    public function testTheNameOfADeletedTypeCanBeReused(): void
    {
        $deleted = $this->persistDeletedType('Legacy review');
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('POST', '/api/task-types', ['name' => 'LEGACY review']);

        self::assertResponseStatusCodeSame(201);
        $json = $this->responseJson();
        self::assertNotSame($deleted->getId(), $json['id']);
        self::assertSame('LEGACY review', $json['name']);
        self::assertTrue($this->findType($deleted->getId())?->isDeleted());
    }

    // ---------------------------------------------------------------- rename

    public function testAnyDeveloperRenamesAType(): void
    {
        $type = $this->persistType('Security review');
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('PATCH', '/api/task-types/'.$type->getId(), ['name' => '  Security audit  ']);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['id' => $type->getId(), 'name' => 'Security audit'], $this->responseJson());
        self::assertSame('Security audit', $this->findType($type->getId())?->getName());
    }

    public function testATypeCanBeRenamedToADifferentCaseOfItsOwnName(): void
    {
        $type = $this->persistType('Security review');
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('PATCH', '/api/task-types/'.$type->getId(), ['name' => 'SECURITY REVIEW']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('SECURITY REVIEW', $this->findType($type->getId())?->getName());
    }

    public function testATypeCanBeRenamedToTheNameOfADeletedType(): void
    {
        $this->persistDeletedType('Legacy review');
        $type = $this->persistType('Security review');
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('PATCH', '/api/task-types/'.$type->getId(), ['name' => 'legacy review']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('legacy review', $this->findType($type->getId())?->getName());
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidPayloads')]
    public function testRenamingWithAnInvalidPayloadIsRejectedAndChangesNothing(array $payload): void
    {
        $type = $this->persistType('Security review');
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('PATCH', '/api/task-types/'.$type->getId(), $payload);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Security review', $this->findType($type->getId())?->getName());
    }

    #[DataProvider('namesOfOtherTypes')]
    public function testRenamingToTheNameOfAnotherTypeIsAConflict(string $name): void
    {
        $this->persistType('Performance');
        $type = $this->persistType('Security review');
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('PATCH', '/api/task-types/'.$type->getId(), ['name' => $name]);

        $this->assertConflict();
        self::assertSame('Security review', $this->findType($type->getId())?->getName());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namesOfOtherTypes(): iterable
    {
        yield 'created type, other case and spaces' => [' PERFORMANCE '];
        yield 'seeded type' => ['bugfix'];
    }

    // ---------------------------------------------------------------- delete

    public function testAFreeTypeIsSoftDeleted(): void
    {
        $type = $this->persistType('Security review');
        $id = $type->getId();
        $this->loginAsAnyDeveloper();
        $count = $this->countTypes();

        $this->client->jsonRequest('DELETE', '/api/task-types/'.$id, ['confirmed' => true]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', (string) $this->client->getResponse()->getContent());

        // Soft delete: the row is kept.
        self::assertSame($count, $this->countTypes());
        $reloaded = $this->findType($id);
        self::assertNotNull($reloaded);
        self::assertTrue($reloaded->isDeleted());
        self::assertSame('Security review', $reloaded->getName());

        $this->client->request('GET', '/api/task-types');
        self::assertResponseStatusCodeSame(200);
        self::assertNotContains($id, array_column($this->responseJson(), 'id'));

        $this->client->request('GET', '/api/task-types/'.$id);
        self::assertResponseStatusCodeSame(404);
    }

    public function testATypeAssociatedWithTeamsButUsedByNoTaskIsDeletedAndDissociated(): void
    {
        $type = $this->persistType('Security review');
        $other = $this->persistType('Security audit');
        $active = $this->persist(new Team('Type API team'));
        $archived = new Team('Type API archived team');
        $archived->archive();
        $this->persist($archived);
        $this->persist(new TeamTaskType($active, $type));
        $this->persist(new TeamTaskType($archived, $type));
        $this->persist(new TeamTaskType($active, $other));
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('DELETE', '/api/task-types/'.$type->getId(), ['confirmed' => true]);

        self::assertResponseStatusCodeSame(204);
        self::assertTrue($this->findType($type->getId())?->isDeleted());
        $connection = static::getContainer()->get(Connection::class);
        // Implicit dissociation from every team, the archived one included.
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM team_task_type WHERE task_type_id = ?', [$type->getId()]));
        // No replacement associated anywhere, the other associations untouched.
        self::assertSame(
            [(int) $other->getId()],
            array_map('intval', $connection->fetchFirstColumn('SELECT task_type_id FROM team_task_type WHERE team_id = ?', [$active->getId()])),
        );
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM team_task_type WHERE team_id = ?', [$archived->getId()]));
        self::assertTrue($this->findTeam($archived->getId())?->isArchived(), 'The archived team stays archived.');
    }

    public function testAnUnconfirmedDeletionOfAnAssociatedTypeChangesNothing(): void
    {
        $type = $this->persistType('Security review');
        $team = $this->persist(new Team('Type API team'));
        $this->persist(new TeamTaskType($team, $type));
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('DELETE', '/api/task-types/'.$type->getId(), []);

        self::assertResponseStatusCodeSame(422);
        self::assertFalse($this->findType($type->getId())?->isDeleted());
        self::assertSame(1, (int) static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM team_task_type WHERE task_type_id = ?',
            [$type->getId()],
        ));
    }

    public function testATypeAssociatedAndUsedByATaskCannotBeDeletedWithoutReplacement(): void
    {
        $type = $this->persistType('Security review');
        $task = $this->persistTask($type);
        $this->persist(new TeamTaskType($task->getTeam(), $type));
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('DELETE', '/api/task-types/'.$type->getId(), ['confirmed' => true]);

        $error = $this->assertConflict();
        self::assertStringContainsStringIgnoringCase('reassign', $error);
        self::assertFalse($this->findType($type->getId())?->isDeleted());
        self::assertSame(1, (int) static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM team_task_type WHERE task_type_id = ?',
            [$type->getId()],
        ), 'The association is kept.');
    }

    public function testATypeUsedByATaskCannotBeDeleted(): void
    {
        $type = $this->persistType('Security review');
        $this->persistTask($type);
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('DELETE', '/api/task-types/'.$type->getId(), ['confirmed' => true]);

        $error = $this->assertConflict();
        self::assertStringContainsStringIgnoringCase('reassign', $error);
        self::assertFalse($this->findType($type->getId())?->isDeleted());
    }

    public function testATypeUsedOnlyByAnArchivedTaskCannotBeDeleted(): void
    {
        $type = $this->persistType('Security review');
        $task = $this->persistTask($type);
        $task->archive();
        $this->entityManager()->flush();
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('DELETE', '/api/task-types/'.$type->getId(), ['confirmed' => true]);

        $error = $this->assertConflict();
        self::assertStringContainsStringIgnoringCase('reassign', $error);
        self::assertFalse($this->findType($type->getId())?->isDeleted());
    }

    public function testDeletionIsDefinitive(): void
    {
        $type = $this->persistDeletedType('Legacy review');
        $id = $type->getId();
        $this->loginAsAnyDeveloper();

        foreach (['/restore', '/undelete', '/reactivate'] as $suffix) {
            $this->client->request('POST', '/api/task-types/'.$id.$suffix);
            self::assertResponseStatusCodeSame(404, $suffix);
        }

        // The type cannot come back through a rename either.
        $this->client->jsonRequest('PATCH', '/api/task-types/'.$id, ['name' => 'Legacy review', 'deleted' => false]);
        self::assertResponseStatusCodeSame(404);

        self::assertTrue($this->findType($id)?->isDeleted());
    }

    public function testSprintHistoryKeepsTheOriginalTypeAfterItsDeletion(): void
    {
        $original = $this->persistType('Security review');
        $replacement = $this->persistType('Security audit');
        $task = $this->persistTask($original);
        $sprint = $this->persist(new Sprint($task->getTeam(), 1, 'Sprint 1'));
        $occurrence = $this->persist(SprintOccurrence::planned($sprint, $task, 3.0));
        $occurrenceId = $occurrence->getId();
        $originalId = $original->getId();

        // Reassignment of the task (flow of TASK 024, simulated here).
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE task SET type_id = ? WHERE id = ?',
            [$replacement->getId(), $task->getId()],
        );
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('DELETE', '/api/task-types/'.$originalId, ['confirmed' => true]);

        self::assertResponseStatusCodeSame(204);
        $this->entityManager()->clear();
        $reloaded = $this->entityManager()->find(SprintOccurrence::class, $occurrenceId);
        self::assertNotNull($reloaded);
        self::assertSame($originalId, $reloaded->getTypeAtEntry()->getId());
        self::assertSame('Security review', $reloaded->getTypeAtEntry()->getName());
        self::assertTrue($reloaded->getTypeAtEntry()->isDeleted());
        self::assertSame($replacement->getId(), $reloaded->getTask()->getType()->getId());
    }

    // ---------------------------------------------------------------- helpers

    private function assertConflict(): string
    {
        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $error = $this->responseJson()['error'] ?? null;
        self::assertIsString($error);
        self::assertNotSame('', trim($error));

        return $error;
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private function request(string $method, string $url, ?array $payload): void
    {
        if (null === $payload) {
            $this->client->request($method, $url);
        } else {
            $this->client->jsonRequest($method, $url, $payload);
        }
    }

    private function loginAsAnyDeveloper(): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);
        $developer = $registration->register('alice@example.com', 'Alice', self::PASSWORD);

        $this->client->jsonRequest('POST', '/api/login', ['email' => 'alice@example.com', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);

        return $developer;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function persist(object $entity): object
    {
        $this->entityManager()->persist($entity);
        $this->entityManager()->flush();

        return $entity;
    }

    private function persistType(string $name): TaskType
    {
        return $this->persist(new TaskType($name));
    }

    private function persistDeletedType(string $name): TaskType
    {
        $type = $this->persistType($name);
        static::getContainer()->get(TaskTypeDeletion::class)->delete($type);

        return $type;
    }

    private function persistTask(TaskType $type): Task
    {
        $creator = new Developer(\sprintf('creator-%s@example.com', bin2hex(random_bytes(4))), 'Creator');
        $creator->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $project = new Project(\sprintf('Type API project %s', bin2hex(random_bytes(4))));
        $team = new Team(\sprintf('Type API task team %s', bin2hex(random_bytes(4))));
        $task = new Task('A task', $project, $team, $type, $creator);
        foreach ([$creator, $project, $team, $task] as $entity) {
            $this->entityManager()->persist($entity);
        }
        $this->entityManager()->flush();

        return $task;
    }

    private function findTeam(?int $id): ?Team
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();

        return $entityManager->find(Team::class, $id);
    }

    private function findType(?int $id): ?TaskType
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();

        return $entityManager->find(TaskType::class, $id);
    }

    private function countTypes(): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM task_type');
    }

    /**
     * @return array<mixed>
     */
    private function responseJson(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
