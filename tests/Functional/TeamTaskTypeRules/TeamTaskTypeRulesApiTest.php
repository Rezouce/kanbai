<?php

namespace App\Tests\Functional\TeamTaskTypeRules;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Task\ReadyForWork;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 023: editing the rules of a type/team association through the API.
 *
 * - PATCH /api/teams/{teamId}/task-types/{taskTypeId}
 *   JSON {"requiredApprovals"?: int, "storyPointsRequired"?: bool}
 *   -> 200 the association JSON {"taskType": {"id", "name"}, "requiredApprovals": int,
 *      "storyPointsRequired": bool}. Partial update: an absent field is unchanged.
 *      Any authenticated developer, members of the team or not; archived teams included.
 *   -> 422 when requiredApprovals is negative or not an integer, or storyPointsRequired is
 *      not a boolean (nothing changed).
 *   -> 404 {"error"} for an unknown team, an unknown type, or a type not associated with the team.
 *   -> 401 JSON of the firewall for anonymous calls.
 *
 * The new rules apply immediately to existing tasks (Ready for work, computed on the fly by
 * App\Service\Task\ReadyForWork); existing approvals are kept; other (team, type) pairs keep
 * their rules; tasks without story points stay in the active sprint when story points become
 * mandatory.
 */
final class TeamTaskTypeRulesApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testAnonymousCallsAreRejected(): void
    {
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2, true);

        $this->client->jsonRequest('PATCH', $this->url($team, $type), ['requiredApprovals' => 0]);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame(['required_approvals' => 2, 'story_points_required' => true], $this->rules($team, $type));
    }

    public function testAMemberChangesBothRules(): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $dave);
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2, true);
        $this->loginAs('dave@example.com');

        $this->client->jsonRequest('PATCH', $this->url($team, $type), ['requiredApprovals' => 0, 'storyPointsRequired' => false]);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $expected = ['taskType' => ['id' => $type->getId(), 'name' => $type->getName()], 'requiredApprovals' => 0, 'storyPointsRequired' => false];
        self::assertSame($expected, $this->responseJson());
        self::assertSame(['required_approvals' => 0, 'story_points_required' => false], $this->rules($team, $type));

        $this->client->request('GET', '/api/teams/'.$team->getId().'/task-types');
        self::assertSame([$expected], $this->responseJson());
    }

    public function testANonMemberMayChangeTheRules(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $alice);
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2, true);
        $this->loginAs('dave@example.com');

        $this->client->jsonRequest('PATCH', $this->url($team, $type), ['requiredApprovals' => 4]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['required_approvals' => 4, 'story_points_required' => true], $this->rules($team, $type));
    }

    public function testRulesOfAnArchivedTeamCanBeChanged(): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistArchivedTeam('Legacy', $dave);
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2, true);
        $this->loginAs('dave@example.com');

        $this->client->jsonRequest('PATCH', $this->url($team, $type), ['storyPointsRequired' => false]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['required_approvals' => 2, 'story_points_required' => false], $this->rules($team, $type));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array{required_approvals: int, story_points_required: bool}, int, bool}>
     */
    public static function partialPayloads(): iterable
    {
        yield 'required approvals only' => [['requiredApprovals' => 5], ['required_approvals' => 5, 'story_points_required' => false], 5, false];
        yield 'story points only' => [['storyPointsRequired' => true], ['required_approvals' => 3, 'story_points_required' => true], 3, true];
        yield 'empty body' => [[], ['required_approvals' => 3, 'story_points_required' => false], 3, false];
    }

    /**
     * @param array<string, mixed>                                         $payload
     * @param array{required_approvals: int, story_points_required: bool} $expectedRules
     */
    #[DataProvider('partialPayloads')]
    public function testAbsentFieldsAreUnchanged(array $payload, array $expectedRules, int $requiredApprovals, bool $storyPointsRequired): void
    {
        $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 3, false);
        $this->loginAs('dave@example.com');

        $this->client->jsonRequest('PATCH', $this->url($team, $type), $payload);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            ['taskType' => ['id' => $type->getId(), 'name' => $type->getName()], 'requiredApprovals' => $requiredApprovals, 'storyPointsRequired' => $storyPointsRequired],
            $this->responseJson(),
        );
        self::assertSame($expectedRules, $this->rules($team, $type));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidPayloads(): iterable
    {
        yield 'negative approvals' => [['requiredApprovals' => -1, 'storyPointsRequired' => false]];
        yield 'decimal approvals' => [['requiredApprovals' => 1.5]];
        yield 'string approvals' => [['requiredApprovals' => 'two']];
        yield 'non-boolean story points' => [['requiredApprovals' => 0, 'storyPointsRequired' => 'yes']];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidPayloads')]
    public function testInvalidRulesAreRejectedAndNothingChanges(array $payload): void
    {
        $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2, true);
        $this->loginAs('dave@example.com');

        $this->client->jsonRequest('PATCH', $this->url($team, $type), $payload);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['required_approvals' => 2, 'story_points_required' => true], $this->rules($team, $type));
    }

    public function testRulesOfOtherPairsAreUnchanged(): void
    {
        $this->register('dave@example.com', 'Dave');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $otherType = $this->persistType('Bug');
        $this->persistAssociation($core, $type, 2, true);
        $this->persistAssociation($core, $otherType, 2, true);
        $this->persistAssociation($platform, $type, 2, true);
        $this->loginAs('dave@example.com');

        $this->client->jsonRequest('PATCH', $this->url($core, $type), ['requiredApprovals' => 0, 'storyPointsRequired' => false]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['required_approvals' => 2, 'story_points_required' => true], $this->rules($core, $otherType));
        self::assertSame(['required_approvals' => 2, 'story_points_required' => true], $this->rules($platform, $type));
    }

    public function testATypeNotAssociatedWithTheTeamIsNotFound(): void
    {
        $this->register('dave@example.com', 'Dave');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($platform, $type, 2, true);
        $this->loginAs('dave@example.com');

        $this->client->jsonRequest('PATCH', $this->url($core, $type), ['requiredApprovals' => 0]);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame(0, $this->countAssociationRows($core, $type));
        self::assertSame(['required_approvals' => 2, 'story_points_required' => true], $this->rules($platform, $type));
    }

    public function testUnknownTeamIsNotFound(): void
    {
        $this->register('dave@example.com', 'Dave');
        $type = $this->persistType('Feature');
        $this->loginAs('dave@example.com');

        $this->client->jsonRequest('PATCH', '/api/teams/999999999/task-types/'.$type->getId(), ['requiredApprovals' => 0]);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
    }

    public function testUnknownTypeIsNotFound(): void
    {
        $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core');
        $this->loginAs('dave@example.com');

        $this->client->jsonRequest('PATCH', '/api/teams/'.$team->getId().'/task-types/999999999', ['requiredApprovals' => 0]);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
    }

    // ---------------------------------------------------------------- effects on tasks

    public function testLoweringTheRequiredApprovalsMakesATaskReadyForWork(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2, true);
        $task = $this->persistTask($team, $type, $alice, $bob);
        self::assertFalse($this->readyForWork()->isReady($this->reloadTask($task)));
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', $this->url($team, $type), ['requiredApprovals' => 1]);

        self::assertResponseStatusCodeSame(200);
        self::assertTrue($this->readyForWork()->isReady($this->reloadTask($task)));
    }

    public function testRaisingTheRequiredApprovalsRemovesReadyForWorkAndKeepsTheApprovals(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2, true);
        $task = $this->persistTask($team, $type, $alice, $bob, $carol);
        self::assertTrue($this->readyForWork()->isReady($this->reloadTask($task)));
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', $this->url($team, $type), ['requiredApprovals' => 3]);

        self::assertResponseStatusCodeSame(200);
        $reloaded = $this->reloadTask($task);
        self::assertFalse($this->readyForWork()->isReady($reloaded));
        self::assertSame(2, $reloaded->countApprovals());
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM approval WHERE task_id = ?', [$task->getId()]));
    }

    public function testMakingStoryPointsMandatoryKeepsTasksWithoutStoryPointsInTheActiveSprint(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core', $alice);
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2, false);
        $task = $this->persistTask($team, $type, $alice);
        $task = $this->reloadTask($task);
        $entityManager = $this->entityManager();
        $sprint = new Sprint($task->getTeam(), 1, 'Sprint 1 - Core '.$this->suffix);
        $entityManager->persist($sprint);
        $entityManager->persist(SprintOccurrence::planned($sprint, $task, null));
        $entityManager->flush();
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', $this->url($team, $type), ['storyPointsRequired' => true]);

        self::assertResponseStatusCodeSame(200);
        self::assertTrue($this->responseJson()['storyPointsRequired']);
        self::assertSame(1, (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM sprint_occurrence o JOIN sprint s ON s.id = o.sprint_id WHERE o.task_id = ? AND s.id = ? AND s.ended_at IS NULL',
            [$task->getId(), $sprint->getId()],
        ));
        self::assertNull($this->connection()->fetchOne('SELECT story_points FROM task WHERE id = ?', [$task->getId()]));
    }

    // ---------------------------------------------------------------- helpers

    private function url(Team $team, TaskType $type): string
    {
        return '/api/teams/'.$team->getId().'/task-types/'.$type->getId();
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

    private function persistTeam(string $name, Developer ...$members): Team
    {
        $team = new Team($name);
        foreach ($members as $member) {
            $team->addMember($this->managed($member));
        }
        $this->entityManager()->persist($team);
        $this->entityManager()->flush();

        return $team;
    }

    private function persistArchivedTeam(string $name, Developer ...$members): Team
    {
        $team = $this->persistTeam($name, ...$members);
        $sprint = new Sprint($team, 1, 'Sprint 1 - '.$name);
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

    private function persistAssociation(Team $team, TaskType $type, int $requiredApprovals, bool $storyPointsRequired): void
    {
        $association = new TeamTaskType($this->managedTeam($team), $this->managedType($type));
        $association->changeRequiredApprovals($requiredApprovals);
        $association->changeStoryPointsRequired($storyPointsRequired);
        $this->entityManager()->persist($association);
        $this->entityManager()->flush();
    }

    /** A task without story points, approved by the given developers. */
    private function persistTask(Team $team, TaskType $type, Developer $creator, Developer ...$approvers): Task
    {
        $entityManager = $this->entityManager();
        $project = new Project('Project '.bin2hex(random_bytes(6)));
        $task = new Task('A task', $project, $this->managedTeam($team), $this->managedType($type), $this->managed($creator));
        foreach ($approvers as $approver) {
            $task->approve($this->managed($approver));
        }
        $entityManager->persist($project);
        $entityManager->persist($task);
        $entityManager->flush();

        return $task;
    }

    private function reloadTask(Task $task): Task
    {
        $this->entityManager()->clear();
        $reloaded = $this->entityManager()->find(Task::class, $task->getId());
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    private function managed(Developer $developer): Developer
    {
        $entityManager = $this->entityManager();
        if ($entityManager->contains($developer)) {
            return $developer;
        }

        $managed = $entityManager->find(Developer::class, $developer->getId());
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

    /**
     * @return array{required_approvals: int, story_points_required: bool}
     */
    private function rules(Team $team, TaskType $type): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT required_approvals, story_points_required FROM team_task_type WHERE team_id = ? AND task_type_id = ?',
            [$team->getId(), $type->getId()],
        );
        self::assertIsArray($row);

        return ['required_approvals' => (int) $row['required_approvals'], 'story_points_required' => (bool) $row['story_points_required']];
    }

    private function countAssociationRows(Team $team, TaskType $type): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM team_task_type WHERE team_id = ? AND task_type_id = ?',
            [$team->getId(), $type->getId()],
        );
    }

    private function readyForWork(): ReadyForWork
    {
        return static::getContainer()->get(ReadyForWork::class);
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
