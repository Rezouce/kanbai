<?php

namespace App\Tests\Functional\Concurrency;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 153: the type reassignment paths (dissociation with replacement, global deletion with
 * replacement) load the tasks without locking them and rely on the version of Task
 * (#[ORM\Version], TASK 136). A task changed by another request between this read and the flush
 * makes Doctrine throw an OptimisticLockException.
 *
 * Expected behaviour: an explicit 409 {"error": non-empty string, "code": "concurrent_modification"}
 * (application/json), never a 500; everything is rolled back (association and type kept, task
 * still of its type). The simulated concurrent write runs on the same connection, inside the
 * transaction of the request, so it is rolled back too: it is not asserted.
 *
 * Concurrency simulated with ConcurrentCommit::afterLoad(): the "other request" bumps the version
 * of the task right after the request under test hydrated it.
 */
final class TaskTypeReassignmentConcurrencyTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testATaskChangedDuringADissociationWithReplacementIsAnExplicitConflict(): void
    {
        [$team, $type, $replacement, $taskId] = $this->fixture();
        $race = $this->afterTaskRead($taskId);

        $this->client->jsonRequest('DELETE', \sprintf('/api/teams/%d/task-types/%d', $team->getId(), $type->getId()), [
            'replacementTaskTypeId' => $replacement->getId(),
            'scope' => 'all',
        ]);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertConcurrentModification();
        self::assertSame($type->getId(), (int) $this->connection()->fetchOne('SELECT type_id FROM task WHERE id = ?', [$taskId]));
        self::assertSame(1, (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM team_task_type WHERE team_id = ? AND task_type_id = ?',
            [$team->getId(), $type->getId()],
        ));
    }

    public function testATaskChangedDuringAGlobalDeletionWithReplacementIsAnExplicitConflict(): void
    {
        [, $type, $replacement, $taskId] = $this->fixture();
        $race = $this->afterTaskRead($taskId);

        $this->client->jsonRequest('DELETE', '/api/task-types/'.$type->getId(), ['replacementTaskTypeId' => $replacement->getId(), 'confirmed' => true]);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertConcurrentModification();
        self::assertSame($type->getId(), (int) $this->connection()->fetchOne('SELECT type_id FROM task WHERE id = ?', [$taskId]));
        self::assertNull($this->connection()->fetchOne('SELECT deleted_at FROM task_type WHERE id = ?', [$type->getId()]));
    }

    public function testTheApiStaysUsableAfterTheConflict(): void
    {
        [$team, $type, $replacement, $taskId] = $this->fixture();
        $race = $this->afterTaskRead($taskId);
        $this->client->jsonRequest('DELETE', \sprintf('/api/teams/%d/task-types/%d', $team->getId(), $type->getId()), [
            'replacementTaskTypeId' => $replacement->getId(),
            'scope' => 'all',
        ]);
        self::assertTrue($race->fired());
        self::assertResponseStatusCodeSame(409);

        // Retried on the current state, the dissociation succeeds.
        $this->client->jsonRequest('DELETE', \sprintf('/api/teams/%d/task-types/%d', $team->getId(), $type->getId()), [
            'replacementTaskTypeId' => $replacement->getId(),
            'scope' => 'all',
        ]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame($replacement->getId(), (int) $this->connection()->fetchOne('SELECT type_id FROM task WHERE id = ?', [$taskId]));
    }

    private function assertConcurrentModification(): void
    {
        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertIsString($json['error'] ?? null);
        self::assertNotSame('', $json['error']);
        self::assertSame('concurrent_modification', $json['code'] ?? null);
    }

    private function afterTaskRead(int $taskId): ConcurrentCommit
    {
        $this->entityManager()->clear();

        return ConcurrentCommit::afterLoad($this->entityManager(), Task::class, $taskId, static function (Connection $connection) use ($taskId): void {
            $connection->executeStatement("UPDATE task SET title = 'Changed concurrently', version = version + 1 WHERE id = ?", [$taskId]);
        });
    }

    /**
     * Alice, member of Core, logged in; Core associated with Feature and Bug; a task of Core of type Feature.
     *
     * @return array{Team, TaskType, TaskType, int}
     */
    private function fixture(): array
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = new Team('Core '.$this->suffix);
        $team->addMember($alice);
        $this->entityManager()->persist($team);
        $type = $this->persistType('Feature');
        $replacement = $this->persistType('Bug');
        $this->persistAssociation($team, $type);
        $this->persistAssociation($team, $replacement);
        $taskId = (int) $this->persistTask($team, $type, $alice)->getId();
        $this->loginAs('alice@example.com');

        return [$team, $type, $replacement, $taskId];
    }

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, self::PASSWORD);
    }

    private function loginAs(string $email): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->jsonRequest('POST', '/api/login', ['email' => $email, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
    }

    private function persistType(string $name): TaskType
    {
        $type = new TaskType($name.' '.$this->suffix);
        $this->entityManager()->persist($type);
        $this->entityManager()->flush();

        return $type;
    }

    private function persistAssociation(Team $team, TaskType $type): void
    {
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $this->entityManager()->persist($association);
        $this->entityManager()->flush();
    }

    private function persistTask(Team $team, TaskType $type, Developer $creator): Task
    {
        $project = new Project('Project '.bin2hex(random_bytes(6)));
        $task = new Task('Contended', $project, $team, $type, $creator);
        $task->setBacklogPosition(1);
        $this->entityManager()->persist($project);
        $this->entityManager()->persist($task);
        $this->entityManager()->flush();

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
}
