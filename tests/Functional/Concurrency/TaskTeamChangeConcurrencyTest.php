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
 * TASK 075: team change of a task (POST /api/tasks/{id}/team) against concurrent changes.
 *
 * Concurrency simulated with ConcurrentCommit::afterLoad(): the "other request" commits its
 * change right after the request under test read the task (controller), before the service
 * takes its locks. The service must decide on the state read again under its locks.
 *
 * Expected behaviour:
 * - An archived task cannot change team (open point of TASK 032): 409 {"error"}, nothing changes,
 *   whether it was archived long ago or right after the request read it.
 * - A task deleted after the request read it (deleted while the request waited for the lock):
 *   404 {"error"} (open point of TASK 032: never a 500, never a 200 on a missing row).
 * - A task moved concurrently to another team is moved from its real team; moved concurrently to
 *   the requested team, the request is refused (422, current team).
 * - A task put in an active sprint, or a type dissociated from the new team, after the read is
 *   refused like without concurrency (409 and 422): the rules are checked again at write time.
 * - Every refusal: JSON body {"error": non-empty string}, Content-Type application/json.
 */
final class TaskTeamChangeConcurrencyTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Same kernel and EntityManager for every request: the listeners of the test stay registered.
        $this->client->disableReboot();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testAnArchivedTaskCannotChangeTeam(): void
    {
        [$alice, $core, $platform, $type] = $this->twoTeams();
        $task = $this->persistTask($core, $type, $alice, position: 4);
        $task->archive($alice, 'Not needed anymore');
        $this->entityManager()->flush();
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/team', ['teamId' => $platform->getId()]);

        $this->assertExplicitError(409);
        $this->assertStoredTeamAndPosition($task->getId(), $core, 4);
    }

    public function testATaskArchivedAfterItWasReadCannotChangeTeam(): void
    {
        [$alice, $core, $platform, $type] = $this->twoTeams();
        $taskId = $this->persistTask($core, $type, $alice, position: 4)->getId();
        $this->loginAs('alice@example.com');
        $race = $this->afterTaskRead($taskId, 'UPDATE task SET archived_at = NOW() WHERE id = ?', [$taskId]);

        $this->client->jsonRequest('POST', '/api/tasks/'.$taskId.'/team', ['teamId' => $platform->getId()]);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(409);
        $this->assertStoredTeamAndPosition($taskId, $core, 4);
    }

    public function testATaskDeletedWhileWaitingForTheLockIsNotFound(): void
    {
        [$alice, $core, $platform, $type] = $this->twoTeams();
        $taskId = $this->persistTask($core, $type, $alice, position: 4)->getId();
        $this->loginAs('alice@example.com');
        $race = $this->afterTaskRead($taskId, 'DELETE FROM task WHERE id = ?', [$taskId]);

        $this->client->jsonRequest('POST', '/api/tasks/'.$taskId.'/team', ['teamId' => $platform->getId()]);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(404);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM task WHERE id = ?', [$taskId]));
    }

    public function testATaskMovedConcurrentlyIsMovedFromItsRealTeam(): void
    {
        [$alice, $core, $platform, $type] = $this->twoTeams();
        $other = $this->persistTeam('Other');
        $this->persistAssociation($other, $type);
        $taskId = $this->persistTask($core, $type, $alice, position: 4)->getId();
        $this->persistTask($platform, $type, $alice, position: 10);
        $this->loginAs('alice@example.com');
        // Another request moved the task from Core to Other after this one read it.
        $race = $this->afterTaskRead($taskId, 'UPDATE task SET team_id = ?, backlog_position = -1 WHERE id = ?', [$other->getId(), $taskId]);

        $this->client->jsonRequest('POST', '/api/tasks/'.$taskId.'/team', ['teamId' => $platform->getId()]);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        self::assertResponseStatusCodeSame(200);
        $json = $this->responseJson();
        self::assertSame($platform->getId(), $json['team']['id']);
        self::assertSame(9, $json['backlogPosition']);
        $this->assertStoredTeamAndPosition($taskId, $platform, 9);
    }

    public function testATaskMovedConcurrentlyToTheRequestedTeamIsRefused(): void
    {
        [$alice, $core, $platform, $type] = $this->twoTeams();
        $taskId = $this->persistTask($core, $type, $alice, position: 4)->getId();
        $this->loginAs('alice@example.com');
        $race = $this->afterTaskRead($taskId, 'UPDATE task SET team_id = ?, backlog_position = -3 WHERE id = ?', [$platform->getId(), $taskId]);

        $this->client->jsonRequest('POST', '/api/tasks/'.$taskId.'/team', ['teamId' => $platform->getId()]);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(422);
        $this->assertStoredTeamAndPosition($taskId, $platform, -3);
    }

    public function testATaskPutInAnActiveSprintAfterItWasReadCannotMove(): void
    {
        [$alice, $core, $platform, $type] = $this->twoTeams();
        $taskId = $this->persistTask($core, $type, $alice, position: 4)->getId();
        $coreId = $core->getId();
        $typeId = $type->getId();
        $this->loginAs('alice@example.com');
        // A sprint of Core started with the task after this request read it.
        $this->entityManager()->clear();
        $race = ConcurrentCommit::afterLoad($this->entityManager(), Task::class, $taskId, static function (Connection $connection) use ($coreId, $taskId, $typeId): void {
            $sprintId = (int) $connection->fetchOne("INSERT INTO sprint (number, name, started_at, team_id) VALUES (1, 'Sprint 1 - concurrent', NOW(), ?) RETURNING id", [$coreId]);
            $connection->executeStatement(
                "INSERT INTO sprint_occurrence (added_after_start, added_at, status_at_start, expected_status, sprint_id, task_id, type_at_entry_id) VALUES (false, NOW(), 'todo', 'done', ?, ?, ?)",
                [$sprintId, $taskId, $typeId],
            );
        });

        $this->client->jsonRequest('POST', '/api/tasks/'.$taskId.'/team', ['teamId' => $platform->getId()]);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(409);
        $this->assertStoredTeamAndPosition($taskId, $core, 4);
    }

    public function testATypeDissociatedFromTheNewTeamAfterTheReadIsRefusedAtWriteTime(): void
    {
        [$alice, $core, $platform, $type] = $this->twoTeams();
        $taskId = $this->persistTask($core, $type, $alice, position: 4)->getId();
        $this->loginAs('alice@example.com');
        // The (Platform, type) rule is removed after the request read the task.
        $race = $this->afterTaskRead($taskId, 'DELETE FROM team_task_type WHERE team_id = ? AND task_type_id = ?', [$platform->getId(), $type->getId()]);

        $this->client->jsonRequest('POST', '/api/tasks/'.$taskId.'/team', ['teamId' => $platform->getId(), 'typeId' => $type->getId()]);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(422);
        $this->assertStoredTeamAndPosition($taskId, $core, 4);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param list<mixed> $params
     */
    private function afterTaskRead(?int $taskId, string $sql, array $params): ConcurrentCommit
    {
        self::assertNotNull($taskId);
        // The request must hydrate the task itself (and fire the listener) when it reads it.
        $this->entityManager()->clear();

        return ConcurrentCommit::afterLoad(
            $this->entityManager(),
            Task::class,
            $taskId,
            static function (Connection $connection) use ($sql, $params): void {
                $connection->executeStatement($sql, $params);
            },
        );
    }

    private function assertExplicitError(int $status): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->responseJson();
        self::assertArrayHasKey('error', $json);
        self::assertIsString($json['error']);
        self::assertNotSame('', trim($json['error']));
    }

    private function assertStoredTeamAndPosition(?int $taskId, Team $team, int $position): void
    {
        $row = $this->connection()->fetchAssociative('SELECT team_id, backlog_position FROM task WHERE id = ?', [$taskId]);
        self::assertIsArray($row, 'The task must still exist.');
        self::assertSame(['team_id' => $team->getId(), 'backlog_position' => $position], array_map('intval', $row));
    }

    /**
     * Alice, Core and Platform, a type associated with both.
     *
     * @return array{Developer, Team, Team, TaskType}
     */
    private function twoTeams(): array
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($core, $type);
        $this->persistAssociation($platform, $type);

        return [$alice, $core, $platform, $type];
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

    private function persistTeam(string $name): Team
    {
        $team = new Team($name.' '.$this->suffix);
        $this->entityManager()->persist($team);
        $this->entityManager()->flush();

        return $team;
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

    private function persistTask(Team $team, TaskType $type, Developer $creator, int $position): Task
    {
        $project = new Project('Project '.bin2hex(random_bytes(6)));
        $task = new Task('Contended', $project, $team, $type, $creator);
        $task->setBacklogPosition($position);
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
