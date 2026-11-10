<?php

namespace App\Tests\Functional\TaskTeamChange;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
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
 * TASK 032: changing the team of a task through the API.
 *
 * - POST /api/tasks/{id}/team (authenticated) JSON {"teamId": int, "typeId"?: int|null}
 *   -> 200 the task JSON (App\Service\Task\TaskViewFactory, see TaskCreationApiTest).
 *   - Any authenticated developer (membership of either team not required).
 *   - 409 {"error"}: the task takes part in an active sprint; nothing is changed. A task whose
 *     sprints are all closed is in the backlog and may move.
 *   - 422 {"error"} (nothing changed): teamId missing or not an integer, typeId not an integer;
 *     unknown or archived team; the current team; typeId missing/null while the current type
 *     is not associated with the new team ("choose a type of the new team"); typeId unknown,
 *     deleted, or not associated with the new team.
 *   - typeId absent/null and the current type associated with the new team: the type is kept;
 *     a given typeId associated with the new team may differ from the current type.
 *   - Approvals kept ("approvalCount" unchanged) and re-evaluated with the new (team, type) rules
 *     ("readyForWork", "requiredApprovals").
 *   - The task becomes first in the backlog of the new team: backlogPosition = (minimum position
 *     of the non-archived tasks of the new team) - 1, or 0 when there is none; other tasks keep
 *     their positions.
 *   - Project and assignees unchanged; past sprint occurrences unchanged.
 * - 404 {"error"} for an unknown task. Anonymous: 401 JSON of the firewall.
 */
final class TaskTeamChangeApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ---------------------------------------------------------------- access

    public function testAnonymousChangeIsRejected(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($core, $type, 0);
        $this->persistAssociation($platform, $type, 0);
        $task = $this->persistTask($core, $type, $alice);

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/team', ['teamId' => $platform->getId()]);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame($core->getId(), $this->storedTeamId($task));
    }

    public function testAnUnknownTaskIsNotFound(): void
    {
        $this->register('alice@example.com', 'Alice');
        $platform = $this->persistTeam('Platform');
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/999999999/team', ['teamId' => $platform->getId()]);

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $this->responseJson());
    }

    // ---------------------------------------------------------------- success

    public function testMovesTheTaskAndReturnsIt(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $this->register('dave@example.com', 'Dave');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($core, $type, 2);
        $this->persistAssociation($platform, $type, 1);
        $task = $this->persistTask($core, $type, $alice, position: 3, assignees: [$bob], approvers: [$bob]);
        $project = $this->managedTask($task)->getProject();
        $this->persistTask($platform, $type, $alice, position: 8);
        // Dave is a member of neither team.
        $this->loginAs('dave@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/team', ['teamId' => $platform->getId()]);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->responseJson();
        $expectedKeys = ['id', 'title', 'description', 'dod', 'project', 'team', 'type', 'storyPoints', 'status', 'backlogPosition', 'blocked', 'readyForWork', 'approvalCount', 'requiredApprovals', 'creator', 'assignees', 'version', 'createdAt', 'updatedAt'];
        $actualKeys = array_keys($json);
        sort($expectedKeys);
        sort($actualKeys);
        self::assertSame($expectedKeys, $actualKeys);
        self::assertSame($task->getId(), $json['id']);
        self::assertSame(['id' => $platform->getId(), 'name' => 'Platform'], $json['team']);
        self::assertSame(['id' => $type->getId(), 'name' => $type->getName()], $json['type']);
        self::assertSame(['id' => $project->getId(), 'name' => $project->getName()], $json['project']);
        self::assertSame(7, $json['backlogPosition']);
        self::assertSame(1, $json['approvalCount']);
        self::assertSame(1, $json['requiredApprovals']);
        self::assertTrue($json['readyForWork']);
        self::assertSame([['id' => $bob->getId(), 'name' => 'Bob', 'avatar' => null]], $json['assignees']);
        self::assertSame(['id' => $alice->getId(), 'name' => 'Alice', 'avatar' => null], $json['creator']);

        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);
        $detail = $this->responseJson();
        self::assertSame($platform->getId(), $detail['team']['id']);
        self::assertSame(7, $detail['backlogPosition']);
        self::assertSame($project->getId(), $detail['project']['id']);
    }

    public function testAGivenTypeOfTheNewTeamIsApplied(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $feature = $this->persistType('Feature');
        $story = $this->persistType('Story');
        $this->persistAssociation($core, $feature, 0);
        $this->persistAssociation($platform, $story, 3);
        $task = $this->persistTask($core, $feature, $alice, approvers: [$bob]);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/team', ['teamId' => $platform->getId(), 'typeId' => $story->getId()]);

        self::assertResponseStatusCodeSame(200);
        $json = $this->responseJson();
        self::assertSame(['id' => $platform->getId(), 'name' => 'Platform'], $json['team']);
        self::assertSame(['id' => $story->getId(), 'name' => $story->getName()], $json['type']);
        self::assertSame(1, $json['approvalCount']);
        self::assertSame(3, $json['requiredApprovals']);
        self::assertFalse($json['readyForWork']);
        self::assertSame(0, $json['backlogPosition']);
        self::assertSame($story->getId(), $this->storedTypeId($task));
    }

    public function testATaskWhoseSprintIsClosedCanMove(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($core, $type, 0);
        $this->persistAssociation($platform, $type, 0);
        $task = $this->persistTask($core, $type, $alice);
        $sprint = $this->persistSprintWith($core, $task, closed: true);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/team', ['teamId' => $platform->getId()]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($platform->getId(), $this->storedTeamId($task));
        self::assertSame($core->getId(), (int) $this->connection()->fetchOne('SELECT team_id FROM sprint WHERE id = ?', [$sprint->getId()]));
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM sprint_occurrence WHERE task_id = ? AND sprint_id = ?', [$task->getId(), $sprint->getId()]));
    }

    // ---------------------------------------------------------------- refusals

    public function testATaskInAnActiveSprintCannotMove(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($core, $type, 0);
        $this->persistAssociation($platform, $type, 0);
        $task = $this->persistTask($core, $type, $alice, position: 4);
        $this->persistSprintWith($core, $task, closed: false);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/team', ['teamId' => $platform->getId()]);

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        $this->assertUnchanged($task, $core, $type, 4);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedChanges(): iterable
    {
        yield 'unknown team' => ['unknown team'];
        yield 'archived team' => ['archived team'];
        yield 'same team' => ['same team'];
        yield 'type required but missing' => ['type missing'];
        yield 'type required but null' => ['type null'];
        yield 'unknown type' => ['unknown type'];
        yield 'deleted type' => ['deleted type'];
        yield 'type not associated with the new team' => ['type not associated'];
        yield 'missing teamId' => ['missing teamId'];
        yield 'teamId not an integer' => ['teamId string'];
        yield 'typeId not an integer' => ['typeId string'];
    }

    #[DataProvider('refusedChanges')]
    public function testRefusedChangesAreRejectedAndNothingChanges(string $case): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $other = $this->persistTeam('Other');
        $legacy = $this->persistArchivedTeam('Legacy');
        $feature = $this->persistType('Feature');
        $bug = $this->persistType('Bug');
        $story = $this->persistType('Story');
        $deleted = $this->persistType('Deleted');
        $this->persistAssociation($core, $feature, 0);
        $this->persistAssociation($core, $bug, 0);
        $this->persistAssociation($legacy, $feature, 0);
        $this->persistAssociation($other, $feature, 0);
        // Platform does not accept Feature (the current type): a type must be chosen.
        $this->persistAssociation($platform, $story, 0);
        $this->persistAssociation($platform, $deleted, 0);
        $managedDeleted = $this->managedType($deleted);
        $managedDeleted->markAsDeleted();
        $this->entityManager()->flush();
        $task = $this->persistTask($core, $feature, $alice, position: 4);
        $this->loginAs('alice@example.com');

        $payload = match ($case) {
            'unknown team' => ['teamId' => 999999999],
            'archived team' => ['teamId' => $legacy->getId()],
            'same team' => ['teamId' => $core->getId()],
            'type missing' => ['teamId' => $platform->getId()],
            'type null' => ['teamId' => $platform->getId(), 'typeId' => null],
            'unknown type' => ['teamId' => $platform->getId(), 'typeId' => 999999999],
            'deleted type' => ['teamId' => $platform->getId(), 'typeId' => $deleted->getId()],
            // Bug is associated with the old team only.
            'type not associated' => ['teamId' => $platform->getId(), 'typeId' => $bug->getId()],
            'missing teamId' => ['typeId' => $story->getId()],
            'teamId string' => ['teamId' => 'platform', 'typeId' => $story->getId()],
            'typeId string' => ['teamId' => $other->getId(), 'typeId' => 'feature'],
        };

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/team', $payload);

        self::assertResponseStatusCodeSame(422);
        if (!\in_array($case, ['missing teamId', 'teamId string', 'typeId string'], true)) {
            self::assertArrayHasKey('error', $this->responseJson());
        }
        $this->assertUnchanged($task, $core, $feature, 4);
    }

    // ---------------------------------------------------------------- helpers

    private function assertUnchanged(Task $task, Team $team, TaskType $type, int $position): void
    {
        $row = $this->connection()->fetchAssociative('SELECT team_id, type_id, backlog_position FROM task WHERE id = ?', [$task->getId()]);
        self::assertIsArray($row);
        self::assertSame(
            ['team_id' => $team->getId(), 'type_id' => $type->getId(), 'backlog_position' => $position],
            array_map('intval', $row),
        );
    }

    private function storedTeamId(Task $task): int
    {
        return (int) $this->connection()->fetchOne('SELECT team_id FROM task WHERE id = ?', [$task->getId()]);
    }

    private function storedTypeId(Task $task): int
    {
        return (int) $this->connection()->fetchOne('SELECT type_id FROM task WHERE id = ?', [$task->getId()]);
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
        $team = new Team($name);
        $this->entityManager()->persist($team);
        $this->entityManager()->flush();

        return $team;
    }

    private function persistArchivedTeam(string $name): Team
    {
        $team = $this->persistTeam($name);
        $sprint = new Sprint($team, 1, 'Sprint 1 - '.$name.' '.$this->suffix);
        $this->entityManager()->persist($sprint);
        $this->entityManager()->flush();
        $sprint->close();
        $team->archive();
        $this->entityManager()->flush();

        return $team;
    }

    /** Type names get a random suffix so that they never collide with seeded or other types. */
    private function persistType(string $name): TaskType
    {
        $type = new TaskType($name.' '.$this->suffix);
        $this->entityManager()->persist($type);
        $this->entityManager()->flush();

        return $type;
    }

    private function persistAssociation(Team $team, TaskType $type, int $requiredApprovals): void
    {
        $association = new TeamTaskType($this->managedTeam($team), $this->managedType($type));
        $association->changeRequiredApprovals($requiredApprovals);
        $this->entityManager()->persist($association);
        $this->entityManager()->flush();
    }

    /**
     * Each task gets its own project (unique random name).
     *
     * @param list<Developer> $assignees
     * @param list<Developer> $approvers
     */
    private function persistTask(Team $team, TaskType $type, Developer $creator, int $position = 0, array $assignees = [], array $approvers = []): Task
    {
        $project = new Project('Project '.bin2hex(random_bytes(6)));
        $task = new Task('Existing', $project, $this->managedTeam($team), $this->managedType($type), $this->managed($creator));
        $task->setBacklogPosition($position);
        foreach ($assignees as $assignee) {
            $task->assign($this->managed($assignee));
        }
        foreach ($approvers as $approver) {
            $task->approve($this->managed($approver));
        }
        $this->entityManager()->persist($project);
        $this->entityManager()->persist($task);
        $this->entityManager()->flush();

        return $task;
    }

    private function persistSprintWith(Team $team, Task $task, bool $closed): Sprint
    {
        $sprint = new Sprint($this->managedTeam($team), 1, 'Sprint 1 '.$this->suffix);
        $this->entityManager()->persist($sprint);
        $this->entityManager()->persist(SprintOccurrence::planned($sprint, $this->managedTask($task), null));
        $this->entityManager()->flush();
        if ($closed) {
            $sprint->close();
            $this->entityManager()->flush();
        }

        return $sprint;
    }

    private function managed(Developer $developer): Developer
    {
        if ($this->entityManager()->contains($developer)) {
            return $developer;
        }
        $managed = $this->entityManager()->find(Developer::class, $developer->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function managedTeam(Team $team): Team
    {
        if ($this->entityManager()->contains($team)) {
            return $team;
        }
        $managed = $this->entityManager()->find(Team::class, $team->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function managedType(TaskType $type): TaskType
    {
        if ($this->entityManager()->contains($type)) {
            return $type;
        }
        $managed = $this->entityManager()->find(TaskType::class, $type->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function managedTask(Task $task): Task
    {
        if ($this->entityManager()->contains($task)) {
            return $task;
        }
        $managed = $this->entityManager()->find(Task::class, $task->getId());
        self::assertNotNull($managed);

        return $managed;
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
