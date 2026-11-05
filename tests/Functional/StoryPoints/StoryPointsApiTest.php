<?php

namespace App\Tests\Functional\StoryPoints;

use App\Entity\Developer;
use App\Entity\Project;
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
 * TASK 028: task story points through the API.
 *
 * - PATCH /api/tasks/{id} (authenticated, TASK 027 partial update) -> 200 with the task JSON (same
 *   shape as GET /api/tasks/{id}). Story points part:
 *   - "storyPoints": a JSON number >= 0 (integer or decimal, any precision, no increment imposed)
 *     is stored and returned exactly; null clears them; absent key: unchanged.
 *   - negative, non-finite (e.g. 1e400, decoded as INF) or non-number (string "3", boolean) -> 422,
 *     nothing changed (the other fields of the same request included).
 * - POST /api/tasks (TASK 026): same rules; this file only adds the cases TASK 026 does not cover
 *   (high precision decimals, non-finite number).
 * - Empty story points are accepted at creation and editing even when the (team, type) association
 *   requires story points: that rule is checked only when the task enters a sprint (TASK 049/051).
 */
final class StoryPointsApiTest extends WebTestCase
{
    use TaskViewComparisonTrait;

    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ---------------------------------------------------------------- editing

    /**
     * Non-integer values only: they come back as JSON floats and can be compared strictly.
     *
     * @return iterable<string, array{float}>
     */
    public static function decimalValues(): iterable
    {
        yield 'three and a half' => [3.5];
        yield 'quarter' => [0.25];
        yield 'three decimals' => [1.333];
        yield 'not a multiple of 0.5' => [0.7];
        yield 'one third' => [1 / 3];
        yield 'many digits' => [1234.5678901234];
    }

    #[DataProvider('decimalValues')]
    public function testADecimalValueIsStoredAndReturnedExactly(float $storyPoints): void
    {
        $task = $this->persistTaskWithStoryPoints(8.0);
        $this->loginAs('alice@example.com');

        $json = $this->patch($task, ['storyPoints' => $storyPoints]);

        self::assertSame($storyPoints, $json['storyPoints']);
        self::assertSame($storyPoints, $this->storedStoryPoints($task));
        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);
        self::assertTaskViewSameAsDetail($json, $this->responseJson());
    }

    public function testAnIntegerValueIsAccepted(): void
    {
        $task = $this->persistTaskWithStoryPoints(null);
        $this->loginAs('alice@example.com');

        $json = $this->patch($task, ['storyPoints' => 5]);

        self::assertIsNumeric($json['storyPoints']);
        self::assertSame(5.0, (float) $json['storyPoints']);
        self::assertSame(5.0, $this->storedStoryPoints($task));
    }

    public function testZeroIsAccepted(): void
    {
        $task = $this->persistTaskWithStoryPoints(3.0);
        $this->loginAs('alice@example.com');

        $json = $this->patch($task, ['storyPoints' => 0]);

        self::assertNotNull($json['storyPoints']);
        self::assertIsNumeric($json['storyPoints']);
        self::assertSame(0.0, (float) $json['storyPoints']);
        self::assertSame(0.0, $this->storedStoryPoints($task));
    }

    public function testNullClearsTheStoryPoints(): void
    {
        $task = $this->persistTaskWithStoryPoints(3.5);
        $this->loginAs('alice@example.com');

        $json = $this->patch($task, ['storyPoints' => null]);

        self::assertArrayHasKey('storyPoints', $json);
        self::assertNull($json['storyPoints']);
        self::assertNull($this->connection()->fetchOne('SELECT story_points FROM task WHERE id = ?', [$task->getId()]));
    }

    public function testAnAbsentKeyKeepsTheStoryPoints(): void
    {
        $task = $this->persistTaskWithStoryPoints(3.5);
        $this->loginAs('alice@example.com');

        $json = $this->patch($task, ['title' => 'Renamed']);

        self::assertSame('Renamed', $json['title']);
        self::assertSame(3.5, $json['storyPoints']);
        self::assertSame(3.5, $this->storedStoryPoints($task));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidValues(): iterable
    {
        yield 'negative integer' => [-1];
        yield 'negative decimal' => [-0.5];
        yield 'numeric string' => ['3'];
        yield 'decimal string' => ['2.5'];
        yield 'non-numeric string' => ['big'];
        yield 'boolean' => [true];
        yield 'array' => [[3]];
    }

    #[DataProvider('invalidValues')]
    public function testAnInvalidValueIsRejectedAndNothingChanges(mixed $storyPoints): void
    {
        $task = $this->persistTaskWithStoryPoints(3.5);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Renamed', 'storyPoints' => $storyPoints]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(3.5, $this->storedStoryPoints($task));
        self::assertSame('Estimate me', $this->connection()->fetchOne('SELECT title FROM task WHERE id = ?', [$task->getId()]));
    }

    public function testANonFiniteValueIsRejectedAndNothingChanges(): void
    {
        $task = $this->persistTaskWithStoryPoints(3.5);
        $this->loginAs('alice@example.com');

        // 1e400 overflows a double: PHP decodes it as INF.
        $this->client->request('PATCH', '/api/tasks/'.$task->getId(), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: '{"storyPoints": 1e400}');

        self::assertResponseStatusCodeSame(422);
        self::assertSame(3.5, $this->storedStoryPoints($task));
    }

    public function testAnonymousEditingIsRejected(): void
    {
        $task = $this->persistTaskWithStoryPoints(3.5);

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['storyPoints' => 1.5]);

        self::assertResponseStatusCodeSame(401);
        self::assertSame(3.5, $this->storedStoryPoints($task));
    }

    // ---------------------------------------------------------------- mandatory rule not applied here

    public function testStoryPointsCanBeEmptyWhenTheTeamRulesRequireThem(): void
    {
        $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, storyPointsRequired: true);
        $project = $this->persistProject('Website');
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks', [
            'title' => 'Estimate later', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId(),
        ]);
        self::assertResponseStatusCodeSame(201);
        $created = $this->responseJson();
        self::assertNull($created['storyPoints']);

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$created['id'], ['storyPoints' => 2.5]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(2.5, $this->responseJson()['storyPoints']);

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$created['id'], ['storyPoints' => null]);
        self::assertResponseStatusCodeSame(200);
        self::assertNull($this->responseJson()['storyPoints']);
        self::assertNull($this->connection()->fetchOne('SELECT story_points FROM task WHERE id = ?', [$created['id']]));
    }

    // ---------------------------------------------------------------- creation (complements TASK 026)

    #[DataProvider('decimalValues')]
    public function testCreationKeepsADecimalValueExactly(float $storyPoints): void
    {
        $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, storyPointsRequired: true);
        $project = $this->persistProject('Website');
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks', [
            'title' => 'Estimated', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId(),
            'storyPoints' => $storyPoints,
        ]);

        self::assertResponseStatusCodeSame(201);
        $json = $this->responseJson();
        self::assertSame($storyPoints, $json['storyPoints']);
        self::assertSame($storyPoints, (float) $this->connection()->fetchOne('SELECT story_points FROM task WHERE id = ?', [$json['id']]));
    }

    public function testCreationRejectsANonFiniteValue(): void
    {
        $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, storyPointsRequired: false);
        $project = $this->persistProject('Website');
        $this->loginAs('alice@example.com');
        $body = \sprintf('{"title": "Overflow", "teamId": %d, "typeId": %d, "projectId": %d, "storyPoints": 1e400}', $team->getId(), $type->getId(), $project->getId());

        $this->client->request('POST', '/api/tasks', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: $body);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM task WHERE team_id = ?', [$team->getId()]));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function patch(Task $task, array $payload): array
    {
        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), $payload);
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        return $this->responseJson();
    }

    /** A task of Alice (registered here) in a team whose rules require story points. */
    private function persistTaskWithStoryPoints(?float $storyPoints): Task
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, storyPointsRequired: true);
        $project = $this->persistProject('Website');
        $task = new Task('Estimate me', $project, $this->managedTeam($team), $this->managedType($type), $this->managed($alice));
        $task->setStoryPoints($storyPoints);
        $this->entityManager()->persist($task);
        $this->entityManager()->flush();

        return $task;
    }

    private function storedStoryPoints(Task $task): ?float
    {
        $value = $this->connection()->fetchOne('SELECT story_points FROM task WHERE id = ?', [$task->getId()]);

        return null === $value ? null : (float) $value;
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

    /** Project names get a random suffix: they are unique (case-insensitively). */
    private function persistProject(string $name): Project
    {
        $project = new Project($name.' '.$this->suffix);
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

    private function persistAssociation(Team $team, TaskType $type, bool $storyPointsRequired): void
    {
        $association = new TeamTaskType($this->managedTeam($team), $this->managedType($type));
        $association->changeStoryPointsRequired($storyPointsRequired);
        $this->entityManager()->persist($association);
        $this->entityManager()->flush();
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
