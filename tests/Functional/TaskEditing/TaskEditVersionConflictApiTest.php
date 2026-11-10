<?php

namespace App\Tests\Functional\TaskEditing;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 136: optimistic version control of the task content (decision: #[ORM\Version] on Task).
 *
 * Without it, two developers reading the same task then editing it overwrite each other silently
 * (read-modify-write outside any lock: the locks of TaskEditing only serialize the writes, not
 * the reads the clients based their changes on).
 *
 * Expected behaviour:
 * - The Task JSON (GET /api/tasks/{id}, PATCH response, and every other Task JSON) has
 *   "version": a positive integer, stored by Doctrine (#[ORM\Version]) and incremented by every
 *   update of the task row.
 * - PATCH /api/tasks/{id} accepts an optional "version" (integer): the version the client read.
 *   With an actual change and a version different from the stored one (read under the locks of
 *   TaskEditing): 409 {"error", "code": "task_version_conflict"}, nothing changed (other fields
 *   of the same request included). 409, not 412: the precondition is a body field, not an
 *   If-Match header, and the API answers every conflict with the current state with 409.
 * - With the current version: applied, the response carries the new (greater) version.
 * - Without "version": no check, the last write wins (compatibility with the existing clients).
 * - A PATCH without actual change stays a no-op (200), whatever the version.
 * - A non-integer "version": 422 (#[MapRequestPayload]), nothing changed.
 */
final class TaskEditVersionConflictApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testTheTaskJsonExposesTheVersion(): void
    {
        $alice = $this->register('alice', 'Alice');
        $task = $this->persistTask('Fix login', $alice);
        $this->loginAs('alice');

        $version = $this->readVersion($task);

        self::assertGreaterThanOrEqual(1, $version);
        self::assertSame($version, (int) $this->connection()->fetchOne('SELECT version FROM task WHERE id = ?', [$task->getId()]));
    }

    public function testAnEditWithTheCurrentVersionIsAppliedAndIncrementsIt(): void
    {
        $alice = $this->register('alice', 'Alice');
        $task = $this->persistTask('Fix login', $alice);
        $this->loginAs('alice');
        $version = $this->readVersion($task);

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Fix the login page', 'version' => $version]);

        self::assertResponseStatusCodeSame(200);
        $json = $this->responseJson();
        self::assertSame('Fix the login page', $json['title']);
        self::assertIsInt($json['version']);
        self::assertGreaterThan($version, $json['version']);
        self::assertSame($json['version'], $this->readVersion($task));
    }

    public function testASecondEditBasedOnAStaleReadIsAnExplicitConflict(): void
    {
        $alice = $this->register('alice', 'Alice');
        $this->register('bob', 'Bob');
        $task = $this->persistTask('Fix login', $alice, self::doc('Original description'), self::doc('Original DoD'));

        // Alice and Bob both read the task (same version).
        $this->loginAs('alice');
        $aliceRead = $this->readVersion($task);
        $this->loginAs('bob');
        $bobRead = $this->readVersion($task);
        self::assertSame($aliceRead, $bobRead);

        // Alice edits first.
        $this->loginAs('alice');
        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Fix the login page', 'version' => $aliceRead]);
        self::assertResponseStatusCodeSame(200);
        $afterAlice = $this->responseJson()['version'];

        // Bob edits with the version he read: refused, Alice's change is kept, Bob's is not applied.
        $this->loginAs('bob');
        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), [
            'title' => 'Repair login',
            'description' => self::doc('Bob description'),
            'dod' => self::doc('Bob DoD'),
            'version' => $bobRead,
        ]);

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->responseJson();
        self::assertSame('task_version_conflict', $json['code'] ?? null);
        self::assertIsString($json['error'] ?? null);
        self::assertNotSame('', trim($json['error']));
        $this->assertStored($task, 'Fix the login page', self::doc('Original description'), self::doc('Original DoD'));
        self::assertSame($afterAlice, $this->readVersion($task), 'A refused edit does not change the version.');

        // Bob re-reads and retries: applied.
        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['dod' => self::doc('Bob DoD'), 'version' => $this->readVersion($task)]);
        self::assertResponseStatusCodeSame(200);
        $this->assertStored($task, 'Fix the login page', self::doc('Original description'), self::doc('Bob DoD'));
    }

    public function testAnEditWithoutVersionIsNotChecked(): void
    {
        $alice = $this->register('alice', 'Alice');
        $task = $this->persistTask('Fix login', $alice);
        $this->loginAs('alice');
        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'First']);
        self::assertResponseStatusCodeSame(200);

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Second']);

        self::assertResponseStatusCodeSame(200);
        $this->assertStored($task, 'Second', null, null);
    }

    public function testAStaleVersionWithoutActualChangeIsANoOp(): void
    {
        $alice = $this->register('alice', 'Alice');
        $task = $this->persistTask('Fix login', $alice);
        $this->loginAs('alice');
        $stale = $this->readVersion($task);
        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Fix the login page', 'version' => $stale]);
        self::assertResponseStatusCodeSame(200);
        $current = $this->responseJson()['version'];

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Fix the login page', 'version' => $stale]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($current, $this->responseJson()['version']);
        $this->assertStored($task, 'Fix the login page', null, null);
    }

    public function testANonIntegerVersionIsUnprocessable(): void
    {
        $alice = $this->register('alice', 'Alice');
        $task = $this->persistTask('Fix login', $alice);
        $this->loginAs('alice');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Fix the login page', 'version' => 'latest']);

        self::assertResponseStatusCodeSame(422);
        $this->assertStored($task, 'Fix login', null, null);
    }

    // ---------------------------------------------------------------- helpers

    private function readVersion(Task $task): int
    {
        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);
        $json = $this->responseJson();
        self::assertArrayHasKey('version', $json);
        self::assertIsInt($json['version']);

        return $json['version'];
    }

    /**
     * @param array<string, mixed>|null $description
     * @param array<string, mixed>|null $dod
     */
    private function assertStored(Task $task, string $title, ?array $description, ?array $dod): void
    {
        $row = $this->connection()->fetchAssociative('SELECT title, description, dod FROM task WHERE id = ?', [$task->getId()]);
        self::assertIsArray($row);
        self::assertSame($title, $row['title']);
        self::assertSame($description, null === $row['description'] ? null : json_decode((string) $row['description'], true, flags: \JSON_THROW_ON_ERROR));
        self::assertSame($dod, null === $row['dod'] ? null : json_decode((string) $row['dod'], true, flags: \JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private static function doc(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    }

    private function register(string $name, string $displayName): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($this->suffix.'-'.$name.'@example.com', $displayName, self::PASSWORD);
    }

    private function loginAs(string $name): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->jsonRequest('POST', '/api/login', ['email' => $this->suffix.'-'.$name.'@example.com', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * A backlog task (never in a sprint, not archived): editable.
     *
     * @param array<string, mixed>|null $description
     * @param array<string, mixed>|null $dod
     */
    private function persistTask(string $title, Developer $creator, ?array $description = null, ?array $dod = null): Task
    {
        $em = $this->entityManager();
        $unique = $this->suffix.' '.bin2hex(random_bytes(4));
        $project = new Project('Project '.$unique);
        $team = new Team('Team '.$unique);
        $type = new TaskType('Type '.$unique);
        $creator = $em->find(Developer::class, $creator->getId());
        self::assertNotNull($creator);
        $task = new Task($title, $project, $team, $type, $creator);
        $task->setDescription($description);
        $task->setDod($dod);
        foreach ([$project, $team, $type, $task] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        return $task;
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function responseJson(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
