<?php

namespace App\Tests\Functional\TeamTaskTypeDissociation;

use App\Entity\Developer;
use App\Entity\Project;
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
 * TASK 134: dissociating a type that is not associated with the team.
 *
 * DELETE /api/teams/{teamId}/task-types/{taskTypeId} [{"replacementTaskTypeId", "scope"}]
 * when the type exists but is not associated with the team (never associated, associated with
 * another team only, or already dissociated):
 * - 404 {"error"} naming the type -- the (team, type) association is the resource being
 *   deleted and it does not exist; same status and message as editing the rules of a
 *   non-associated type (PUT /api/teams/{teamId}/task-types/{taskTypeId}/rules,
 *   TaskTypeNotAssociatedException). No longer an idempotent 204.
 * - whatever the body: none, {}, a valid replacement, or an invalid one (the type itself,
 *   a type associated with no team / another team only, a soft-deleted type);
 * - also when tasks of the team still use the type (legacy data): nothing is reassigned;
 * - team membership is checked first: a non-member gets 403 {"error"}, as for an associated type;
 * - nothing changes: associations (this team and others) and tasks are untouched.
 *
 * Unknown team or type in the path stay 404, malformed bodies stay 422
 * (TeamTaskTypeDissociationApiTest); valid dissociations are unchanged (204).
 */
final class NonAssociatedTypeDissociationApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidReplacementsForANonAssociatedType(): iterable
    {
        foreach (['never associated' => 'none', 'associated with another team only' => 'other team'] as $label => $typeCase) {
            yield $label.', replacement is the type itself' => [$typeCase, 'same'];
            yield $label.', replacement associated with no team' => [$typeCase, 'unassociated'];
            yield $label.', replacement associated with another team only' => [$typeCase, 'other team'];
            yield $label.', soft-deleted replacement' => [$typeCase, 'deleted'];
        }
    }

    #[DataProvider('invalidReplacementsForANonAssociatedType')]
    public function testANonAssociatedTypeWithAnInvalidReplacementIsNotFound(string $typeCase, string $replacementCase): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $dave);
        $platform = $this->persistTeam('Platform', $dave);
        $kept = $this->persistType('Kept');
        $this->persistAssociation($team, $kept);
        $type = $this->persistType('Old');
        $otherTeamTask = null;
        if ('other team' === $typeCase) {
            $this->persistAssociation($platform, $type, 1, false);
            $otherTeamTask = $this->persistTask($platform, $type, $dave);
        }
        $replacement = match ($replacementCase) {
            'same' => $type,
            'unassociated' => $this->persistType('Unassociated'),
            'other team' => $this->persistAssociation($platform, $this->persistType('Elsewhere'))->getTaskType(),
            'deleted' => $this->persistAssociation($team, $this->persistType('Deleted'))->getTaskType(),
        };
        if ('deleted' === $replacementCase) {
            $replacement->markAsDeleted();
            $this->entityManager()->flush();
        }
        $teamBefore = $this->associatedTypeIds($team);
        $platformBefore = $this->associatedTypeIds($platform);
        $this->loginAs('dave@example.com');

        $this->dissociate($team, $type, ['replacementTaskTypeId' => $replacement->getId(), 'scope' => 'all']);

        $this->assertNotAssociatedError($type);
        self::assertSame($teamBefore, $this->associatedTypeIds($team));
        self::assertSame($platformBefore, $this->associatedTypeIds($platform));
        if (null !== $otherTeamTask) {
            self::assertSame($type->getId(), $this->typeIdOf($otherTeamTask));
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null}>
     */
    public static function bodiesWithoutTask(): iterable
    {
        yield 'no body' => [null];
        yield 'empty object' => [[]];
        yield 'valid replacement and scope' => [['replacementTaskTypeId' => '{replacement}', 'scope' => 'unfinished']];
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('bodiesWithoutTask')]
    public function testANonAssociatedTypeWithoutTaskIsNotFound(?array $body): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $dave);
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($team, $replacement);
        $type = $this->persistType('Old');
        if (null !== $body && '{replacement}' === ($body['replacementTaskTypeId'] ?? null)) {
            $body['replacementTaskTypeId'] = $replacement->getId();
        }
        $this->loginAs('dave@example.com');

        $this->dissociate($team, $type, $body);

        $this->assertNotAssociatedError($type);
        self::assertSame([$replacement->getId()], $this->associatedTypeIds($team));
        self::assertNotNull($this->entityManager()->find(TaskType::class, $type->getId()), 'the type itself is kept');
    }

    public function testATypeAssociatedWithAnotherTeamOnlyIsNotFoundAndTheOtherAssociationIsKept(): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $core = $this->persistTeam('Core', $dave);
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($platform, $type, 1, false);
        $task = $this->persistTask($platform, $type, $dave);
        $this->loginAs('dave@example.com');

        $this->dissociate($core, $type, null);

        $this->assertNotAssociatedError($type);
        self::assertSame([], $this->associatedTypeIds($core));
        self::assertSame([$type->getId()], $this->associatedTypeIds($platform));
        self::assertSame(['required_approvals' => 1, 'story_points_required' => false], $this->rules($platform, $type));
        self::assertSame($type->getId(), $this->typeIdOf($task));
    }

    public function testDissociatingTwiceIsNotFoundTheSecondTime(): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $dave);
        $kept = $this->persistType('Kept');
        $type = $this->persistType('Old');
        $this->persistAssociation($team, $kept);
        $this->persistAssociation($team, $type);
        $this->loginAs('dave@example.com');

        $this->dissociate($team, $type, null);
        self::assertResponseStatusCodeSame(204);
        self::assertSame('', (string) $this->client->getResponse()->getContent());

        $this->dissociate($team, $type, null);

        $this->assertNotAssociatedError($type);
        self::assertSame([$kept->getId()], $this->associatedTypeIds($team));
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null}>
     */
    public static function bodiesForLegacyTasks(): iterable
    {
        yield 'no body' => [null];
        yield 'valid replacement and scope all' => [['replacementTaskTypeId' => '{replacement}', 'scope' => 'all']];
    }

    /**
     * Legacy data: tasks of the team use a type the team is not associated with. The call is
     * refused as not found and does not reassign them (reassignment belongs to a real
     * dissociation, or to changing each task's type).
     *
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('bodiesForLegacyTasks')]
    public function testANonAssociatedTypeStillUsedByTasksOfTheTeamIsNotFoundAndNothingIsReassigned(?array $body): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $dave);
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($team, $replacement);
        $type = $this->persistType('Old');
        $task = $this->persistTask($team, $type, $dave);
        $archived = $this->persistTask($team, $type, $dave, true);
        if (null !== $body) {
            $body['replacementTaskTypeId'] = $replacement->getId();
        }
        $this->loginAs('dave@example.com');

        $this->dissociate($team, $type, $body);

        $this->assertNotAssociatedError($type);
        self::assertSame($type->getId(), $this->typeIdOf($task));
        self::assertSame($type->getId(), $this->typeIdOf($archived));
        self::assertSame([$replacement->getId()], $this->associatedTypeIds($team));
    }

    public function testANonMemberIsForbiddenEvenWhenTheTypeIsNotAssociated(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $alice);
        $kept = $this->persistType('Kept');
        $this->persistAssociation($team, $kept);
        $type = $this->persistType('Old');
        $this->loginAs('dave@example.com');

        $this->dissociate($team, $type, ['replacementTaskTypeId' => $kept->getId(), 'scope' => 'all']);

        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $error = $this->responseJson()['error'] ?? null;
        self::assertIsString($error);
        self::assertNotSame('', trim($error));
        self::assertSame([$kept->getId()], $this->associatedTypeIds($team));
    }

    // ---------------------------------------------------------------- helpers

    private function assertNotAssociatedError(TaskType $type): void
    {
        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $error = $this->responseJson()['error'] ?? null;
        self::assertIsString($error);
        self::assertNotSame('', trim($error));
        self::assertStringContainsString($type->getName(), $error, 'The error names the non-associated type.');
    }

    /**
     * @param array<string, mixed>|null $body null: no body at all
     */
    private function dissociate(Team $team, TaskType $type, ?array $body): void
    {
        $uri = '/api/teams/'.$team->getId().'/task-types/'.$type->getId();
        if (null === $body) {
            $this->client->request('DELETE', $uri);

            return;
        }

        $this->client->request('DELETE', $uri, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: json_encode((object) $body, \JSON_THROW_ON_ERROR));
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
        $project = new Project('Project '.bin2hex(random_bytes(6)));
        $task = new Task('A task', $project, $team, $type, $this->managed($creator));
        if ($archived) {
            $task->archive();
        }
        $this->entityManager()->persist($project);
        $this->entityManager()->persist($task);
        $this->entityManager()->flush();

        return $task;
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

    private function typeIdOf(Task $task): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT type_id FROM task WHERE id = ?', [$task->getId()]);
    }

    /**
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
