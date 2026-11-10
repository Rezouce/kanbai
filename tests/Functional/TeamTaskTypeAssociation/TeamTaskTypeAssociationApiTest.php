<?php

namespace App\Tests\Functional\TeamTaskTypeAssociation;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Repository\TeamTaskTypeRepository;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 022: associating task types to teams through the API. Anonymous calls get the
 * JSON 401 of the firewall.
 *
 * Association JSON: {"taskType": {"id", "name"}, "requiredApprovals": int, "storyPointsRequired": bool}.
 *
 * - GET    /api/teams/{teamId}/task-types              -> 200 the associations of the team
 *                                                        ordered by type name, soft-deleted
 *                                                        types excluded; any authenticated
 *                                                        developer; 404 unknown team.
 * - PUT    /api/teams/{teamId}/task-types/{taskTypeId} -> 201 the new association (own rules,
 *                                                        defaults 2 approvals / story points
 *                                                        required); 200 when it already existed
 *                                                        (rules unchanged). Team members only:
 *                                                        403 {"error"} otherwise. 404 unknown
 *                                                        team or type, or soft-deleted type.
 *                                                        409 {"error"} for an archived team.
 * - DELETE /api/teams/{teamId}/task-types/{taskTypeId} -> 204 empty body. Team members only
 *                                                        (403). 404 unknown team or type, and
 *                                                        404 {"error"} when the type is not
 *                                                        associated with the team (TASK 134).
 *                                                        409 {"error"} while tasks of that team
 *                                                        (archived ones included) use the type
 *                                                        ("reassign the tasks first", TASK 024).
 *
 * Refused calls change nothing.
 */
final class TeamTaskTypeAssociationApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ---------------------------------------------------------------- authentication

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function routes(): iterable
    {
        yield 'list' => ['GET', '/api/teams/{team}/task-types'];
        yield 'associate' => ['PUT', '/api/teams/{team}/task-types/{type}'];
        yield 'dissociate' => ['DELETE', '/api/teams/{team}/task-types/{type}'];
    }

    #[DataProvider('routes')]
    public function testAnonymousCallsAreRejected(string $method, string $path): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core', $alice);
        $associated = $this->persistType('Associated');
        $this->persistAssociation($team, $associated);
        $other = $this->persistType('Other');
        $target = 'PUT' === $method ? $other : $associated;

        $this->client->request($method, str_replace(['{team}', '{type}'], [(string) $team->getId(), (string) $target->getId()], $path));

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([$associated->getId()], $this->associatedTypeIds($team));
    }

    // ---------------------------------------------------------------- list

    public function testAnyDeveloperListsTheAssociationsOfATeamOrderedByTypeName(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $alice);
        $bravo = $this->persistType('Bravo');
        $alpha = $this->persistType('Alpha');
        $this->persistType('Charlie');
        $this->persistAssociation($team, $bravo, 0, false);
        $this->persistAssociation($team, $alpha);
        $this->loginAs('dave@example.com');

        $this->client->request('GET', '/api/teams/'.$team->getId().'/task-types');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([
            ['taskType' => ['id' => $alpha->getId(), 'name' => $alpha->getName()], 'requiredApprovals' => 2, 'storyPointsRequired' => true],
            ['taskType' => ['id' => $bravo->getId(), 'name' => $bravo->getName()], 'requiredApprovals' => 0, 'storyPointsRequired' => false],
        ], $this->responseJson());
    }

    public function testSoftDeletedTypesAreNotListed(): void
    {
        $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core');
        $kept = $this->persistType('Kept');
        $deleted = $this->persistType('Deleted');
        $this->persistAssociation($team, $kept);
        $this->persistAssociation($team, $deleted);
        $deleted->markAsDeleted();
        $this->entityManager()->flush();
        $this->loginAs('dave@example.com');

        $this->client->request('GET', '/api/teams/'.$team->getId().'/task-types');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([$kept->getId()], array_column(array_column($this->responseJson(), 'taskType'), 'id'));
    }

    public function testATeamWithoutAssociationHasAnEmptyList(): void
    {
        $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core');
        $other = $this->persistTeam('Platform');
        $this->persistAssociation($other, $this->persistType('Elsewhere'));
        $this->loginAs('dave@example.com');

        $this->client->request('GET', '/api/teams/'.$team->getId().'/task-types');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->responseJson());
    }

    public function testAssociationsOfAnUnknownTeamAreNotFound(): void
    {
        $this->register('dave@example.com', 'Dave');
        $this->loginAs('dave@example.com');

        $this->client->request('GET', '/api/teams/999999999/task-types');

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
    }

    // ---------------------------------------------------------------- associate

    public function testAMemberAssociatesATypeWithDefaultRulesAndItIsImmediatelyAvailable(): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $dave);
        $type = $this->persistType('Feature');
        $this->loginAs('dave@example.com');

        $this->client->request('PUT', '/api/teams/'.$team->getId().'/task-types/'.$type->getId());

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $expected = ['taskType' => ['id' => $type->getId(), 'name' => $type->getName()], 'requiredApprovals' => 2, 'storyPointsRequired' => true];
        self::assertSame($expected, $this->responseJson());
        self::assertSame([$type->getId()], $this->associatedTypeIds($team));
        self::assertSame(['required_approvals' => 2, 'story_points_required' => true], $this->rules($team, $type));

        $this->entityManager()->clear();
        $reloadedTeam = $this->entityManager()->find(Team::class, $team->getId());
        $reloadedType = $this->entityManager()->find(TaskType::class, $type->getId());
        self::assertNotNull($reloadedTeam);
        self::assertNotNull($reloadedType);
        self::assertTrue($this->associations()->isAssociated($reloadedTeam, $reloadedType));

        $this->client->request('GET', '/api/teams/'.$team->getId().'/task-types');
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$expected], $this->responseJson());
    }

    public function testAssociatingAnAlreadyAssociatedTypeIsIdempotentAndKeepsItsRules(): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $dave);
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 0, false);
        $this->loginAs('dave@example.com');

        $this->client->request('PUT', '/api/teams/'.$team->getId().'/task-types/'.$type->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            ['taskType' => ['id' => $type->getId(), 'name' => $type->getName()], 'requiredApprovals' => 0, 'storyPointsRequired' => false],
            $this->responseJson(),
        );
        self::assertSame(1, $this->countAssociationRows($team, $type));
        self::assertSame(['required_approvals' => 0, 'story_points_required' => false], $this->rules($team, $type));
    }

    public function testATypeIsSharedBetweenTeamsWithIndependentRules(): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $core = $this->persistTeam('Core', $dave);
        $platform = $this->persistTeam('Platform', $this->managed($dave));
        $type = $this->persistType('Feature');
        $this->loginAs('dave@example.com');

        $this->client->request('PUT', '/api/teams/'.$core->getId().'/task-types/'.$type->getId());
        self::assertResponseStatusCodeSame(201);
        $this->client->request('PUT', '/api/teams/'.$platform->getId().'/task-types/'.$type->getId());
        self::assertResponseStatusCodeSame(201);

        self::assertSame([$type->getId()], $this->associatedTypeIds($core));
        self::assertSame([$type->getId()], $this->associatedTypeIds($platform));

        $coreAssociation = $this->findAssociation($core, $type);
        $coreAssociation->changeRequiredApprovals(0);
        $coreAssociation->changeStoryPointsRequired(false);
        $this->entityManager()->flush();

        self::assertSame(['required_approvals' => 0, 'story_points_required' => false], $this->rules($core, $type));
        self::assertSame(['required_approvals' => 2, 'story_points_required' => true], $this->rules($platform, $type));

        $this->client->request('GET', '/api/teams/'.$platform->getId().'/task-types');
        self::assertSame(
            [['taskType' => ['id' => $type->getId(), 'name' => $type->getName()], 'requiredApprovals' => 2, 'storyPointsRequired' => true]],
            $this->responseJson(),
        );
    }

    public function testANonMemberCannotAssociateATypeToTheTeam(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $alice);
        $this->persistTeam('Platform', $this->managed($dave));
        $type = $this->persistType('Feature');
        $this->loginAs('dave@example.com');

        $this->client->request('PUT', '/api/teams/'.$team->getId().'/task-types/'.$type->getId());

        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([], $this->associatedTypeIds($team));
    }

    public function testAssociatingToAnArchivedTeamIsRefused(): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistArchivedTeam('Legacy', $dave);
        $type = $this->persistType('Feature');
        $this->loginAs('dave@example.com');

        $this->client->request('PUT', '/api/teams/'.$team->getId().'/task-types/'.$type->getId());

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([], $this->associatedTypeIds($team));
    }

    public function testAssociatingASoftDeletedTypeIsNotFound(): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $dave);
        $type = $this->persistType('Gone');
        $type->markAsDeleted();
        $this->entityManager()->flush();
        $this->loginAs('dave@example.com');

        $this->client->request('PUT', '/api/teams/'.$team->getId().'/task-types/'.$type->getId());

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame(0, $this->countAllAssociationRows());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function changes(): iterable
    {
        yield 'associate' => ['PUT'];
        yield 'dissociate' => ['DELETE'];
    }

    #[DataProvider('changes')]
    public function testUnknownTeamIsNotFound(string $method): void
    {
        $this->register('dave@example.com', 'Dave');
        $type = $this->persistType('Feature');
        $this->loginAs('dave@example.com');

        $this->client->request($method, '/api/teams/999999999/task-types/'.$type->getId());

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame(0, $this->countAllAssociationRows());
    }

    #[DataProvider('changes')]
    public function testUnknownTypeIsNotFound(string $method): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $dave);
        $kept = $this->persistType('Kept');
        $this->persistAssociation($team, $kept);
        $this->loginAs('dave@example.com');

        $this->client->request($method, '/api/teams/'.$team->getId().'/task-types/999999999');

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([$kept->getId()], $this->associatedTypeIds($team));
    }

    // ---------------------------------------------------------------- dissociate

    public function testAMemberDissociatesATypeFromTheTeam(): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $dave);
        $removed = $this->persistType('Removed');
        $kept = $this->persistType('Kept');
        $this->persistAssociation($team, $removed);
        $this->persistAssociation($team, $kept);
        $this->loginAs('dave@example.com');

        $this->client->request('DELETE', '/api/teams/'.$team->getId().'/task-types/'.$removed->getId());

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', (string) $this->client->getResponse()->getContent());
        self::assertSame([$kept->getId()], $this->associatedTypeIds($team));
        self::assertNotNull($this->entityManager()->find(TaskType::class, $removed->getId()), 'the type itself is kept');

        $this->client->request('GET', '/api/teams/'.$team->getId().'/task-types');
        self::assertSame([$kept->getId()], array_column(array_column($this->responseJson(), 'taskType'), 'id'));
    }

    public function testDissociatingANonAssociatedTypeIsNotFound(): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $dave);
        $kept = $this->persistType('Kept');
        $this->persistAssociation($team, $kept);
        $other = $this->persistType('Other');
        $this->loginAs('dave@example.com');

        $this->client->request('DELETE', '/api/teams/'.$team->getId().'/task-types/'.$other->getId());

        // TASK 134: no longer an idempotent 204.
        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([$kept->getId()], $this->associatedTypeIds($team));
    }

    public function testDissociatingFromOneTeamKeepsTheOtherAssociationAndItsRules(): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $core = $this->persistTeam('Core', $dave);
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($core, $type);
        $this->persistAssociation($platform, $type, 1, false);
        $this->persistTask($platform, $type, $dave);
        $this->loginAs('dave@example.com');

        $this->client->request('DELETE', '/api/teams/'.$core->getId().'/task-types/'.$type->getId());

        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $this->associatedTypeIds($core));
        self::assertSame([$type->getId()], $this->associatedTypeIds($platform));
        self::assertSame(['required_approvals' => 1, 'story_points_required' => false], $this->rules($platform, $type));
    }

    public function testANonMemberCannotDissociateATypeFromTheTeam(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $alice);
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 1, false);
        $this->loginAs('dave@example.com');

        $this->client->request('DELETE', '/api/teams/'.$team->getId().'/task-types/'.$type->getId());

        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([$type->getId()], $this->associatedTypeIds($team));
        self::assertSame(['required_approvals' => 1, 'story_points_required' => false], $this->rules($team, $type));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function taskStates(): iterable
    {
        yield 'active task' => [false];
        yield 'archived task' => [true];
    }

    #[DataProvider('taskStates')]
    public function testDissociationIsRefusedWhileTasksOfTheTeamUseTheType(bool $archived): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $dave);
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 1, false);
        $task = $this->persistTask($team, $type, $dave, $archived);
        $this->loginAs('dave@example.com');

        $this->client->request('DELETE', '/api/teams/'.$team->getId().'/task-types/'.$type->getId());

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([$type->getId()], $this->associatedTypeIds($team));
        self::assertSame(['required_approvals' => 1, 'story_points_required' => false], $this->rules($team, $type));
        self::assertSame(
            $type->getId(),
            (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT type_id FROM task WHERE id = ?', [$task->getId()]),
        );
    }

    // ---------------------------------------------------------------- helpers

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

    private function persistAssociation(Team $team, TaskType $type, int $requiredApprovals = 2, bool $storyPointsRequired = true): TeamTaskType
    {
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $association->changeStoryPointsRequired($storyPointsRequired);
        $this->entityManager()->persist($association);
        $this->entityManager()->flush();

        return $association;
    }

    private function persistTask(Team $team, TaskType $type, Developer $creator, bool $archived = false): Task
    {
        $entityManager = $this->entityManager();
        $project = new Project('Project '.bin2hex(random_bytes(6)));
        $task = new Task('A task', $project, $this->managedTeam($team), $this->managedType($type), $this->managed($creator));
        if ($archived) {
            $task->archive();
        }
        $entityManager->persist($project);
        $entityManager->persist($task);
        $entityManager->flush();

        return $task;
    }

    private function findAssociation(Team $team, TaskType $type): TeamTaskType
    {
        $association = $this->associations()->findOneByTeamAndType($this->managedTeam($team), $this->managedType($type));
        self::assertNotNull($association);

        return $association;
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
     * Associated type ids read from the database, in id order.
     *
     * @return list<int>
     */
    private function associatedTypeIds(Team $team): array
    {
        return array_map('intval', static::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT task_type_id FROM team_task_type WHERE team_id = ? ORDER BY task_type_id',
            [$team->getId()],
        ));
    }

    /**
     * @return array{required_approvals: int, story_points_required: bool}
     */
    private function rules(Team $team, TaskType $type): array
    {
        $row = static::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT required_approvals, story_points_required FROM team_task_type WHERE team_id = ? AND task_type_id = ?',
            [$team->getId(), $type->getId()],
        );
        self::assertIsArray($row);

        return ['required_approvals' => (int) $row['required_approvals'], 'story_points_required' => (bool) $row['story_points_required']];
    }

    private function countAssociationRows(Team $team, TaskType $type): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM team_task_type WHERE team_id = ? AND task_type_id = ?',
            [$team->getId(), $type->getId()],
        );
    }

    private function countAllAssociationRows(): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM team_task_type');
    }

    private function associations(): TeamTaskTypeRepository
    {
        return static::getContainer()->get(TeamTaskTypeRepository::class);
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
