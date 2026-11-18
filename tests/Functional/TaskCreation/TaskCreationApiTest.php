<?php

namespace App\Tests\Functional\TaskCreation;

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
use App\Tests\Functional\TaskViewComparisonTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 026: task creation and task detail through the API.
 *
 * Task JSON (detail, reused by later tasks):
 *   {"id": int, "title": string, "description": array|null, "dod": array|null,
 *    "project": {"id", "name"}, "team": {"id", "name"}, "type": {"id", "name"},
 *    "storyPoints": float|null, "status": "todo"|"in_progress"|"done", "backlogPosition": int,
 *    "blocked": bool, "readyForWork": bool, "approvalCount": int, "requiredApprovals": int|null,
 *    "creator": {"id", "name", "avatar"}, "assignees": [{"id", "name", "avatar"}],
 *    "createdAt": string (ISO 8601, UTC), "updatedAt": string (ISO 8601, UTC)}
 *   "requiredApprovals" is the rule of the (team, type) association, null when the type is not
 *   associated with the team; "readyForWork" comes from App\Service\Task\ReadyForWork.
 *
 * - POST /api/tasks (authenticated) JSON {"title", "teamId", "typeId", "projectId"?,
 *   "projectName"?, "description"?, "dod"?, "storyPoints"?} -> 201 the task JSON.
 *   - title trimmed, required, 1..255 chars; teamId and typeId required integers; exactly one
 *     of projectId / projectName; storyPoints null or a number >= 0 (decimals allowed, strings
 *     refused); description / dod: TipTap JSON documents stored as given, absent or null = null.
 *     Otherwise 422, nothing created.
 *   - projectId: an existing active project, else 422 (archived: 422 {"error"}).
 *   - projectName (autocomplete): an active project with that name (trimmed, case-insensitive)
 *     is reused; an archived one is refused (422 {"error"}); otherwise a new project is created,
 *     in the same transaction as the task (a refused creation creates no project).
 *   - TASK 197: the 201 answer adds "projectCreated" (boolean) to the task JSON: true iff this
 *     request created the project (never for projectId, nor for a reused project name).
 *   - team: existing and active (archived: 422 {"error"}); type: non-deleted and associated with
 *     the team (else 422 {"error"}).
 *   - status "todo", creator = logged-in developer, no assignees.
 *   - backlog ordered by backlogPosition ASC: the new task gets (minimum position of the team's
 *     non-archived tasks) - 1, or 0 when there is none; other teams are untouched.
 * - GET /api/tasks/{id} (authenticated) -> 200 the task JSON (archived tasks too), 404 {"error"}
 *   for an unknown id.
 * - Anonymous calls: 401 JSON of the firewall.
 */
final class TaskCreationApiTest extends WebTestCase
{
    use TaskViewComparisonTrait;

    private const string PASSWORD = 'S3cret-password!';
    private const string UNSET = '__unset__';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ---------------------------------------------------------------- authentication

    public function testAnonymousCreationIsRejected(): void
    {
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');

        $this->client->jsonRequest('POST', '/api/tasks', [
            'title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId(),
        ]);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame(0, $this->countTasks($team));
    }

    public function testAnonymousDetailIsRejected(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $task = $this->persistTask('Existing', $team, $type, $alice);

        $this->client->request('GET', '/api/tasks/'.$task->getId());

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
    }

    // ---------------------------------------------------------------- creation

    public function testCreatesATaskWithTheRequiredFieldsOnly(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');
        $this->loginAs('alice@example.com');
        $before = new \DateTimeImmutable('-5 seconds');

        $this->client->jsonRequest('POST', '/api/tasks', [
            'title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId(),
        ]);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->responseJson();
        // TASK 197: the creation answer adds "projectCreated" to the Task JSON.
        $expectedKeys = ['id', 'title', 'description', 'dod', 'project', 'team', 'type', 'storyPoints', 'status', 'backlogPosition', 'blocked', 'readyForWork', 'approvalCount', 'requiredApprovals', 'creator', 'assignees', 'version', 'createdAt', 'updatedAt', 'projectCreated'];
        $actualKeys = array_keys($json);
        sort($expectedKeys);
        sort($actualKeys);
        self::assertSame($expectedKeys, $actualKeys);
        self::assertIsInt($json['id']);
        self::assertSame('Fix login', $json['title']);
        self::assertNull($json['description']);
        self::assertNull($json['dod']);
        self::assertSame(['id' => $project->getId(), 'name' => $project->getName()], $json['project']);
        self::assertSame(['id' => $team->getId(), 'name' => 'Core'], $json['team']);
        self::assertSame(['id' => $type->getId(), 'name' => $type->getName()], $json['type']);
        self::assertNull($json['storyPoints']);
        self::assertSame('todo', $json['status']);
        self::assertSame(0, $json['backlogPosition']);
        self::assertFalse($json['blocked']);
        self::assertFalse($json['readyForWork']);
        self::assertSame(0, $json['approvalCount']);
        self::assertSame(2, $json['requiredApprovals']);
        self::assertSame(['id' => $alice->getId(), 'name' => 'Alice', 'avatar' => null], $json['creator']);
        self::assertSame([], $json['assignees']);
        $this->assertRecentUtcDate($json['createdAt'], $before);
        $this->assertRecentUtcDate($json['updatedAt'], $before);

        $row = $this->connection()->fetchAssociative('SELECT * FROM task WHERE id = ?', [$json['id']]);
        self::assertIsArray($row);
        self::assertSame('Fix login', $row['title']);
        self::assertSame($project->getId(), (int) $row['project_id']);
        self::assertSame($team->getId(), (int) $row['team_id']);
        self::assertSame($type->getId(), (int) $row['type_id']);
        self::assertSame($alice->getId(), (int) $row['creator_id']);
        self::assertSame('todo', $row['status']);
        self::assertNull($row['description']);
        self::assertNull($row['dod']);
        self::assertNull($row['story_points']);
        self::assertNull($row['archived_at']);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM task_assignment WHERE task_id = ?', [$json['id']]));

        self::assertFalse($json['projectCreated']);

        $this->client->request('GET', '/api/tasks/'.$json['id']);
        self::assertResponseStatusCodeSame(200);
        unset($json['projectCreated']);
        self::assertTaskViewSameAsDetail($json, $this->responseJson());
    }

    public function testTheCreatorIsTheLoggedInDeveloper(): void
    {
        $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');
        $this->loginAs('bob@example.com');

        $json = $this->createTask(['title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId()]);

        self::assertSame(['id' => $bob->getId(), 'name' => 'Bob', 'avatar' => null], $json['creator']);
        self::assertSame($bob->getId(), (int) $this->connection()->fetchOne('SELECT creator_id FROM task WHERE id = ?', [$json['id']]));
    }

    public function testTheTitleIsTrimmed(): void
    {
        $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');
        $this->loginAs('alice@example.com');

        $json = $this->createTask(['title' => "  Fix login \n", 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId()]);

        self::assertSame('Fix login', $json['title']);
        self::assertSame('Fix login', $this->connection()->fetchOne('SELECT title FROM task WHERE id = ?', [$json['id']]));
    }

    public function testRichDescriptionAndDodAreStoredAsGiven(): void
    {
        $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');
        $this->loginAs('alice@example.com');
        $description = ['type' => 'doc', 'content' => [
            ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Context']]],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Users cannot ', 'marks' => [['type' => 'bold']]], ['type' => 'text', 'text' => 'log in.']]],
        ]];
        $dod = ['type' => 'doc', 'content' => [
            ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'php bin/phpunit passes']]]]]]],
        ]];

        $json = $this->createTask([
            'title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId(),
            'description' => $description, 'dod' => $dod,
        ]);

        self::assertSame($description, $json['description']);
        self::assertSame($dod, $json['dod']);
        $row = $this->connection()->fetchAssociative('SELECT description, dod FROM task WHERE id = ?', [$json['id']]);
        self::assertIsArray($row);
        self::assertSame($description, json_decode((string) $row['description'], true, flags: \JSON_THROW_ON_ERROR));
        self::assertSame($dod, json_decode((string) $row['dod'], true, flags: \JSON_THROW_ON_ERROR));

        $this->client->request('GET', '/api/tasks/'.$json['id']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($description, $this->responseJson()['description']);
        self::assertSame($dod, $this->responseJson()['dod']);
    }

    public function testExplicitNullDescriptionAndDodAreEmpty(): void
    {
        $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');
        $this->loginAs('alice@example.com');

        $json = $this->createTask([
            'title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId(),
            'description' => null, 'dod' => null, 'storyPoints' => null,
        ]);

        self::assertNull($json['description']);
        self::assertNull($json['dod']);
        self::assertNull($json['storyPoints']);
        $row = $this->connection()->fetchAssociative('SELECT description, dod, story_points FROM task WHERE id = ?', [$json['id']]);
        self::assertSame(['description' => null, 'dod' => null, 'story_points' => null], $row);
    }

    /**
     * @return iterable<string, array{int|float}>
     */
    public static function validStoryPoints(): iterable
    {
        yield 'zero' => [0];
        yield 'integer' => [3];
        yield 'decimal' => [2.5];
        yield 'small decimal' => [0.25];
    }

    #[DataProvider('validStoryPoints')]
    public function testStoryPointsAreStored(int|float $storyPoints): void
    {
        $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');
        $this->loginAs('alice@example.com');

        $json = $this->createTask([
            'title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId(),
            'storyPoints' => $storyPoints,
        ]);

        self::assertNotNull($json['storyPoints']);
        self::assertIsNumeric($json['storyPoints']);
        self::assertEqualsWithDelta((float) $storyPoints, (float) $json['storyPoints'], 0.000001);
        $stored = $this->connection()->fetchOne('SELECT story_points FROM task WHERE id = ?', [$json['id']]);
        self::assertNotNull($stored);
        self::assertEqualsWithDelta((float) $storyPoints, (float) $stored, 0.000001);
    }

    // ---------------------------------------------------------------- validation

    /**
     * Overrides applied to a valid payload (self::UNSET removes the key).
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidPayloads(): iterable
    {
        yield 'missing title' => [['title' => self::UNSET]];
        yield 'null title' => [['title' => null]];
        yield 'blank title' => [['title' => '   ']];
        yield 'title too long' => [['title' => str_repeat('a', 256)]];
        yield 'missing team' => [['teamId' => self::UNSET]];
        yield 'non-integer team' => [['teamId' => 'core']];
        yield 'missing type' => [['typeId' => self::UNSET]];
        yield 'non-integer type' => [['typeId' => 'feature']];
        yield 'no project' => [['projectId' => self::UNSET]];
        yield 'null project' => [['projectId' => null]];
        yield 'both project id and name' => [['projectName' => 'Another project']];
        yield 'blank project name' => [['projectId' => self::UNSET, 'projectName' => '   ']];
        yield 'negative story points' => [['storyPoints' => -1]];
        yield 'negative decimal story points' => [['storyPoints' => -0.5]];
        yield 'string story points' => [['storyPoints' => '3']];
        yield 'non-numeric story points' => [['storyPoints' => 'big']];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('invalidPayloads')]
    public function testInvalidPayloadsAreRejectedAndNothingIsCreated(array $overrides): void
    {
        $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');
        $projectsBefore = $this->countProjects();
        $this->loginAs('alice@example.com');
        $payload = ['title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId()];
        foreach ($overrides as $key => $value) {
            if (self::UNSET === $value) {
                unset($payload[$key]);
            } else {
                $payload[$key] = $value;
            }
        }

        $this->client->jsonRequest('POST', '/api/tasks', $payload);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->countTasks($team));
        self::assertSame($projectsBefore, $this->countProjects());
    }

    // ---------------------------------------------------------------- project

    public function testAnUnknownProjectIdIsRejected(): void
    {
        $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks', ['title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => 999999999]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->countTasks($team));
    }

    public function testAnArchivedProjectIdIsRejected(): void
    {
        $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Legacy site', archived: true);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks', ['title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame(0, $this->countTasks($team));
    }

    public function testAProjectNameMatchingAnActiveProjectReusesIt(): void
    {
        $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');
        $projectsBefore = $this->countProjects();
        $this->loginAs('alice@example.com');

        $json = $this->createTask([
            'title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(),
            'projectName' => '  '.mb_strtoupper($project->getName()).' ',
        ]);

        self::assertSame(['id' => $project->getId(), 'name' => $project->getName()], $json['project']);
        self::assertSame($projectsBefore, $this->countProjects());
        self::assertSame($project->getId(), (int) $this->connection()->fetchOne('SELECT project_id FROM task WHERE id = ?', [$json['id']]));
        // TASK 197: an existing project was reused, not created.
        self::assertFalse($json['projectCreated']);
    }

    public function testAProjectNameMatchingAnArchivedProjectIsRejected(): void
    {
        $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Legacy site', archived: true);
        $projectsBefore = $this->countProjects();
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks', [
            'title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(),
            'projectName' => mb_strtolower($project->getName()),
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame(0, $this->countTasks($team));
        self::assertSame($projectsBefore, $this->countProjects());
    }

    public function testANewProjectNameCreatesTheProject(): void
    {
        $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $name = 'Mobile app '.$this->suffix;
        $this->loginAs('alice@example.com');

        $json = $this->createTask(['title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectName' => '  '.$name.'  ']);

        self::assertSame($name, $json['project']['name']);
        $row = $this->connection()->fetchAssociative('SELECT id, name, archived FROM project WHERE LOWER(name) = LOWER(?)', [$name]);
        self::assertIsArray($row);
        self::assertSame($json['project']['id'], (int) $row['id']);
        self::assertSame($name, $row['name']);
        self::assertFalse((bool) $row['archived']);
        self::assertSame((int) $row['id'], (int) $this->connection()->fetchOne('SELECT project_id FROM task WHERE id = ?', [$json['id']]));
        // TASK 197: the client learns that this request created the project (the creation form
        // deletes it when the draft task is cancelled).
        self::assertTrue($json['projectCreated']);
    }

    /**
     * A refused creation with a new project name creates no project.
     *
     * @return iterable<string, array{string}>
     */
    public static function refusedCreationsWithANewProjectName(): iterable
    {
        yield 'archived team' => ['archived team'];
        yield 'type not associated with the team' => ['type not associated'];
        yield 'deleted type' => ['deleted type'];
        yield 'negative story points' => ['negative story points'];
        yield 'blank title' => ['blank title'];
    }

    #[DataProvider('refusedCreationsWithANewProjectName')]
    public function testARefusedCreationDoesNotCreateTheNewProject(string $case): void
    {
        $this->register('alice@example.com', 'Alice');
        $team = 'archived team' === $case ? $this->persistArchivedTeam('Legacy') : $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        if ('type not associated' !== $case) {
            $this->persistAssociation($team, $type, 2);
        }
        if ('deleted type' === $case) {
            $this->managedType($type)->markAsDeleted();
            $this->entityManager()->flush();
        }
        $name = 'Mobile app '.$this->suffix;
        $this->loginAs('alice@example.com');
        $payload = ['title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectName' => $name];
        if ('negative story points' === $case) {
            $payload['storyPoints'] = -2;
        }
        if ('blank title' === $case) {
            $payload['title'] = ' ';
        }

        $this->client->jsonRequest('POST', '/api/tasks', $payload);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->countTasks($team));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM project WHERE LOWER(name) = LOWER(?)', [$name]));
    }

    // ---------------------------------------------------------------- team and type

    public function testAnArchivedTeamIsRejected(): void
    {
        $this->register('alice@example.com', 'Alice');
        $team = $this->persistArchivedTeam('Legacy');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks', ['title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame(0, $this->countTasks($team));
    }

    public function testAnUnknownTeamIsRejected(): void
    {
        $this->register('alice@example.com', 'Alice');
        $type = $this->persistType('Feature');
        $project = $this->persistProject('Website');
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks', ['title' => 'Fix login', 'teamId' => 999999999, 'typeId' => $type->getId(), 'projectId' => $project->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM task WHERE project_id = ?', [$project->getId()]));
    }

    public function testATypeNotAssociatedWithTheTeamIsRejected(): void
    {
        $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($platform, $type, 2);
        $project = $this->persistProject('Website');
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks', ['title' => 'Fix login', 'teamId' => $core->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame(0, $this->countTasks($core));
        self::assertSame(0, $this->countTasks($platform));
    }

    public function testADeletedTypeIsRejectedEvenIfStillAssociated(): void
    {
        $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $this->managedType($type)->markAsDeleted();
        $this->entityManager()->flush();
        $project = $this->persistProject('Website');
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks', ['title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame(0, $this->countTasks($team));
    }

    public function testAnUnknownTypeIsRejected(): void
    {
        $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $project = $this->persistProject('Website');
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks', ['title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => 999999999, 'projectId' => $project->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->countTasks($team));
    }

    // ---------------------------------------------------------------- backlog position

    public function testEachNewTaskIsFirstInTheBacklogOfItsTeam(): void
    {
        $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');
        $this->loginAs('alice@example.com');
        $payload = ['teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId()];

        $first = $this->createTask(['title' => 'First'] + $payload);
        $second = $this->createTask(['title' => 'Second'] + $payload);
        $third = $this->createTask(['title' => 'Third'] + $payload);

        self::assertSame(0, $first['backlogPosition']);
        self::assertSame(-1, $second['backlogPosition']);
        self::assertSame(-2, $third['backlogPosition']);
        self::assertSame(
            ['Third', 'Second', 'First'],
            $this->connection()->fetchFirstColumn('SELECT title FROM task WHERE team_id = ? ORDER BY backlog_position ASC', [$team->getId()]),
        );
    }

    public function testTheNewPositionIgnoresArchivedTasksAndOtherTeams(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($core, $type, 2);
        $project = $this->persistProject('Website');
        $this->persistTask('Low priority', $core, $type, $alice, position: 5);
        $this->persistTask('High priority', $core, $type, $alice, position: 3);
        $this->persistTask('Archived', $core, $type, $alice, position: -10, archived: true);
        $otherTeamTask = $this->persistTask('Other team', $platform, $type, $alice, position: -100);
        $this->loginAs('alice@example.com');

        $json = $this->createTask(['title' => 'New', 'teamId' => $core->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId()]);

        self::assertSame(2, $json['backlogPosition']);
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT backlog_position FROM task WHERE id = ?', [$json['id']]));
        self::assertSame(-100, (int) $this->connection()->fetchOne('SELECT backlog_position FROM task WHERE id = ?', [$otherTeamTask->getId()]));
        self::assertSame(
            ['New', 'High priority', 'Low priority'],
            $this->connection()->fetchFirstColumn('SELECT title FROM task WHERE team_id = ? AND archived_at IS NULL ORDER BY backlog_position ASC', [$core->getId()]),
        );
    }

    // ---------------------------------------------------------------- approval rules

    public function testATaskWithoutRequiredApprovalsIsReadyForWorkAtCreation(): void
    {
        $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 0);
        $project = $this->persistProject('Website');
        $this->loginAs('alice@example.com');

        $json = $this->createTask(['title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId()]);

        self::assertSame(0, $json['requiredApprovals']);
        self::assertSame(0, $json['approvalCount']);
        self::assertTrue($json['readyForWork']);

        $this->client->request('GET', '/api/tasks/'.$json['id']);
        self::assertTrue($this->responseJson()['readyForWork']);
    }

    public function testTheRulesOfTheTeamAreAppliedNotThoseOfAnotherTeam(): void
    {
        $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($core, $type, 2);
        $this->persistAssociation($platform, $type, 0);
        $project = $this->persistProject('Website');
        $this->loginAs('alice@example.com');

        $json = $this->createTask(['title' => 'Fix login', 'teamId' => $core->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId()]);

        self::assertSame(2, $json['requiredApprovals']);
        self::assertFalse($json['readyForWork']);
    }

    // ---------------------------------------------------------------- detail

    public function testTheDetailReflectsApprovalsAssigneesAndBlockage(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $task = $this->persistTask('Existing', $team, $type, $alice, position: 7);
        $managed = $this->entityManager()->find(Task::class, $task->getId());
        self::assertNotNull($managed);
        $managed->approve($this->managed($bob));
        $managed->approve($this->managed($carol));
        $managed->assign($this->managed($carol));
        $managed->assign($this->managed($bob));
        $managed->setStoryPoints(1.5);
        $this->entityManager()->flush();
        $this->loginAs('alice@example.com');

        $this->client->request('GET', '/api/tasks/'.$task->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->responseJson();
        self::assertSame($task->getId(), $json['id']);
        self::assertSame('Existing', $json['title']);
        self::assertSame(7, $json['backlogPosition']);
        self::assertSame(1.5, $json['storyPoints']);
        self::assertSame(2, $json['approvalCount']);
        self::assertSame(2, $json['requiredApprovals']);
        self::assertFalse($json['blocked']);
        self::assertTrue($json['readyForWork']);
        self::assertSame(
            [['id' => $carol->getId(), 'name' => 'Carol', 'avatar' => null], ['id' => $bob->getId(), 'name' => 'Bob', 'avatar' => null]],
            $json['assignees'],
        );

        $managed = $this->entityManager()->find(Task::class, $task->getId());
        self::assertNotNull($managed);
        $managed->block($this->managed($bob), 'Waiting for the API');
        $this->entityManager()->flush();

        $this->client->request('GET', '/api/tasks/'.$task->getId());

        self::assertResponseStatusCodeSame(200);
        $json = $this->responseJson();
        self::assertTrue($json['blocked']);
        self::assertFalse($json['readyForWork']);
    }

    public function testTheDetailOfATaskWhoseTypeIsNoLongerAssociatedHasNoRequiredApprovals(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $task = $this->persistTask('Orphan type', $team, $type, $alice);
        $this->loginAs('alice@example.com');

        $this->client->request('GET', '/api/tasks/'.$task->getId());

        self::assertResponseStatusCodeSame(200);
        $json = $this->responseJson();
        self::assertNull($json['requiredApprovals']);
        self::assertFalse($json['readyForWork']);
    }

    public function testAnArchivedTaskCanStillBeConsulted(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $task = $this->persistTask('Old one', $team, $type, $alice, archived: true);
        $this->loginAs('alice@example.com');

        $this->client->request('GET', '/api/tasks/'.$task->getId());

        self::assertResponseStatusCodeSame(200);
        $json = $this->responseJson();
        self::assertSame($task->getId(), $json['id']);
        self::assertSame('Old one', $json['title']);
    }

    public function testAnUnknownTaskIsNotFound(): void
    {
        $this->register('alice@example.com', 'Alice');
        $this->loginAs('alice@example.com');

        $this->client->request('GET', '/api/tasks/999999999');

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function createTask(array $payload): array
    {
        $this->client->jsonRequest('POST', '/api/tasks', $payload);
        self::assertResponseStatusCodeSame(201);

        return $this->responseJson();
    }

    private function assertRecentUtcDate(mixed $value, \DateTimeImmutable $before): void
    {
        self::assertIsString($value);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|\+00:00)$/', $value);
        $date = new \DateTimeImmutable($value);
        self::assertGreaterThanOrEqual($before, $date);
        self::assertLessThanOrEqual(new \DateTimeImmutable('+5 seconds'), $date);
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

    /** Project names get a random suffix: they are unique (case-insensitively). */
    private function persistProject(string $name, bool $archived = false): Project
    {
        $project = new Project($name.' '.$this->suffix);
        if ($archived) {
            $project->archive();
        }
        $this->entityManager()->persist($project);
        $this->entityManager()->flush();

        return $project;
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

    private function persistTask(string $title, Team $team, TaskType $type, Developer $creator, int $position = 0, bool $archived = false): Task
    {
        $project = new Project('Project '.bin2hex(random_bytes(6)));
        $task = new Task($title, $project, $this->managedTeam($team), $this->managedType($type), $this->managed($creator));
        $task->setBacklogPosition($position);
        if ($archived) {
            $task->archive();
        }
        $this->entityManager()->persist($project);
        $this->entityManager()->persist($task);
        $this->entityManager()->flush();

        return $task;
    }

    private function countTasks(Team $team): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM task WHERE team_id = ?', [$team->getId()]);
    }

    private function countProjects(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM project');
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
