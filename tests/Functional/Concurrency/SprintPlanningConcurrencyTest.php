<?php

namespace App\Tests\Functional\Concurrency;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 075: sprint start (POST /api/teams/{id}/sprints) and task addition to the active sprint
 * (POST /api/teams/{id}/active-sprint/tasks) against concurrent changes.
 *
 * Concurrency simulated with ConcurrentCommit (see there): either right after the request read
 * the team (controller, before the service locks the team row), or right before the request
 * flushes the new sprint (its own checks passed: a concurrent start that only the database
 * constraint "one active sprint per team", partial unique index uniq_sprint_team_active, detects).
 *
 * Expected behaviour:
 * - A team never has two active sprints. A sprint started for the same team after the read: 409
 *   {"error"}, and still a single active sprint. When only the database detects it (unique
 *   violation at flush): 409 {"error"} as well, never a 500, at most one active sprint.
 * - The team, the (team, type) rules (required approvals, story points required, association)
 *   are read again at write time: a team archived or a rule changed after the read refuses the
 *   start / the addition (422 {"error"}), nothing is written.
 * - Every refusal: JSON body {"error": non-empty string}, Content-Type application/json.
 */
final class SprintPlanningConcurrencyTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;
    private Developer $alice;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Same kernel and EntityManager for every request: the listeners of the test stay registered.
        $this->client->disableReboot();
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->register('alice@example.com', 'Alice');
    }

    // ---------------------------------------------------------------- sprint start

    public function testWithoutConcurrentChangeTheStartSucceeds(): void
    {
        [$team, $type] = $this->newTeam();
        $taskId = $this->persistTask($team, $type);
        $this->loginAs('alice@example.com');

        $this->start($team, $taskId);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $this->countActiveSprints($team));
    }

    public function testASprintStartedMeanwhileForTheSameTeamMakesTheSecondStartAConflict(): void
    {
        [$team, $type] = $this->newTeam();
        $taskId = $this->persistTask($team, $type);
        $teamId = (int) $team->getId();
        $this->loginAs('alice@example.com');
        // The first start of another developer, committed after this request read the team.
        $race = $this->afterTeamRead($team, static function (Connection $connection) use ($teamId): void {
            $connection->executeStatement("INSERT INTO sprint (number, name, started_at, team_id) VALUES (1, 'Sprint 1 - concurrent', NOW(), ?)", [$teamId]);
        });

        $this->start($team, $taskId);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(409);
        self::assertSame(1, $this->countActiveSprints($team));
        self::assertSame(0, $this->countOccurrences($taskId));
    }

    public function testAnActiveSprintOnlyTheDatabaseDetectsIsAnExplicitConflict(): void
    {
        [$team, $type] = $this->newTeam();
        $taskId = $this->persistTask($team, $type);
        $teamId = (int) $team->getId();
        $this->loginAs('alice@example.com');
        $this->entityManager()->clear();
        // Another start committed after every check of this request, just before its flush.
        $race = ConcurrentCommit::beforeInsertFlush($this->entityManager(), Sprint::class, static function (Connection $connection) use ($teamId): void {
            $connection->executeStatement("INSERT INTO sprint (number, name, started_at, team_id) VALUES (99, 'Sprint 99 - concurrent', NOW(), ?)", [$teamId]);
        });

        $this->start($team, $taskId);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(409);
        self::assertLessThanOrEqual(1, $this->countActiveSprints($team));
        self::assertSame(0, $this->countOccurrences($taskId));
    }

    public function testATeamArchivedDuringPlanningRefusesTheStart(): void
    {
        [$team, $type] = $this->newTeam();
        $taskId = $this->persistTask($team, $type);
        $teamId = (int) $team->getId();
        $this->loginAs('alice@example.com');
        $race = $this->afterTeamRead($team, static function (Connection $connection) use ($teamId): void {
            $connection->executeStatement('UPDATE team SET archived = true WHERE id = ?', [$teamId]);
        });

        $this->start($team, $taskId);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(422);
        self::assertSame(0, $this->countSprints($team));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ruleChanges(): iterable
    {
        yield 'required approvals raised' => ['UPDATE team_task_type SET required_approvals = 1 WHERE team_id = ? AND task_type_id = ?'];
        yield 'story points now required' => ['UPDATE team_task_type SET story_points_required = true WHERE team_id = ? AND task_type_id = ?'];
        yield 'type dissociated from the team' => ['DELETE FROM team_task_type WHERE team_id = ? AND task_type_id = ?'];
    }

    #[DataProvider('ruleChanges')]
    public function testATypeRuleChangedDuringPlanningIsCheckedAgainAtTheStart(string $sql): void
    {
        [$team, $type] = $this->newTeam();
        $taskId = $this->persistTask($team, $type);
        $params = [(int) $team->getId(), (int) $type->getId()];
        // The rules are loaded, as the planning screens read them.
        self::assertNotNull($this->entityManager()->getRepository(TeamTaskType::class)->findOneBy(['team' => $team, 'taskType' => $type]));
        $this->loginAs('alice@example.com');
        $race = $this->afterTeamRead($team, static function (Connection $connection) use ($sql, $params): void {
            $connection->executeStatement($sql, $params);
        });

        $this->start($team, $taskId);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(422);
        self::assertSame(0, $this->countSprints($team));
    }

    // ---------------------------------------------------------------- task addition

    public function testWithoutConcurrentChangeTheAdditionSucceeds(): void
    {
        [$team, $type] = $this->newTeam();
        $taskId = $this->persistTask($team, $type, storyPoints: 2.0);
        $this->persistActiveSprint($team);
        $this->loginAs('alice@example.com');

        $this->add($team, $taskId);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $this->countOccurrences($taskId));
    }

    public function testARuleChangedDuringTheAdditionIsCheckedAgainAtWriteTime(): void
    {
        [$team, $type] = $this->newTeam();
        $taskId = $this->persistTask($team, $type, storyPoints: 2.0);
        $this->persistActiveSprint($team);
        $params = [(int) $team->getId(), (int) $type->getId()];
        $this->loginAs('alice@example.com');
        $race = $this->afterTeamRead($team, static function (Connection $connection) use ($params): void {
            $connection->executeStatement('UPDATE team_task_type SET required_approvals = 1 WHERE team_id = ? AND task_type_id = ?', $params);
        });

        $this->add($team, $taskId);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(422);
        self::assertSame(0, $this->countOccurrences($taskId));
    }

    public function testATeamArchivedDuringTheAdditionRefusesIt(): void
    {
        [$team, $type] = $this->newTeam();
        $taskId = $this->persistTask($team, $type, storyPoints: 2.0);
        $this->persistActiveSprint($team);
        $teamId = (int) $team->getId();
        $this->loginAs('alice@example.com');
        $race = $this->afterTeamRead($team, static function (Connection $connection) use ($teamId): void {
            $connection->executeStatement('UPDATE team SET archived = true WHERE id = ?', [$teamId]);
        });

        $this->add($team, $taskId);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(422);
        self::assertSame(0, $this->countOccurrences($taskId));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param \Closure(Connection): void $change
     */
    private function afterTeamRead(Team $team, \Closure $change): ConcurrentCommit
    {
        // The request must hydrate the team itself (and fire the listener) when it reads it.
        $this->entityManager()->clear();

        return ConcurrentCommit::afterLoad($this->entityManager(), Team::class, (int) $team->getId(), $change);
    }

    /** No story points, no planned value: the missing story points warning is confirmed. */
    private function start(Team $team, int $taskId): void
    {
        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/sprints', [
            'tasks' => [['taskId' => $taskId, 'storyPoints' => null]],
            'confirmMissingStoryPoints' => true,
            'confirmCapacityWarning' => true,
        ]);
    }

    private function add(Team $team, int $taskId): void
    {
        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/active-sprint/tasks', ['taskId' => $taskId]);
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

    private function countSprints(Team $team): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM sprint WHERE team_id = ?', [$team->getId()]);
    }

    private function countActiveSprints(Team $team): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM sprint WHERE team_id = ? AND ended_at IS NULL', [$team->getId()]);
    }

    private function countOccurrences(int $taskId): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM sprint_occurrence WHERE task_id = ?', [$taskId]);
    }

    /**
     * A team and a type associated with it: no approval required, story points not required.
     *
     * @return array{Team, TaskType}
     */
    private function newTeam(): array
    {
        $em = $this->entityManager();
        $team = new Team('Planning team '.$this->suffix);
        $type = new TaskType('Planning type '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired(false);
        $em->persist($team);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

        return [$team, $type];
    }

    private function persistTask(Team $team, TaskType $type, ?float $storyPoints = null): int
    {
        $em = $this->entityManager();
        $creator = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($creator);
        $project = new Project('Planning project '.$this->suffix);
        $task = new Task('Plan me', $project, $team, $type, $creator);
        $task->setStoryPoints($storyPoints);
        $em->persist($project);
        $em->persist($task);
        $em->flush();

        return (int) $task->getId();
    }

    private function persistActiveSprint(Team $team): void
    {
        $em = $this->entityManager();
        $em->persist(new Sprint($team, 1, 'Sprint 1 - '.$team->getName()));
        $em->flush();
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
