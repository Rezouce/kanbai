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
 * TASK 024: dissociating a type from a team with reassignment of its tasks.
 *
 * DELETE /api/teams/{teamId}/task-types/{taskTypeId}, optional JSON body
 * {"replacementTaskTypeId": int, "scope": "all"|"unfinished"}:
 * - no task of the team uses the type -> 204 empty body (with or without a valid body);
 * - tasks of the team use the type (archived ones included) and neither replacement nor scope
 *   is given (no body, or {}) -> 409 {"error"} (TASK 022 behaviour);
 * - the replacement must be an active (non soft-deleted) type associated with the same team
 *   and different from the dissociated one -> otherwise 422 {"error"};
 * - the scope must be given explicitly, "all" or "unfinished"; missing/invalid scope, a scope
 *   without replacement, or a malformed/unknown replacement id -> 422;
 * - "all": every task of the team using the type (To do, In progress, Done, archived) moves to
 *   the replacement; "unfinished": only To do / In progress ones (archived included), Done ones
 *   keep the old type. Then the association is removed -> 204 empty body;
 * - tasks and associations of other teams are untouched;
 * - team members only (403 {"error"}), anonymous 401, unknown team or type in the path 404.
 *
 * Refused calls change nothing (no task reassigned, association kept).
 */
final class TeamTaskTypeDissociationApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testScopeAllMovesEveryTaskOfTheTeamToTheReplacement(): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $core = $this->persistTeam('Core', $dave);
        $platform = $this->persistTeam('Platform', $dave);
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($core, $old);
        $this->persistAssociation($core, $replacement, 1, false);
        $this->persistAssociation($platform, $old, 3, false);
        $todo = $this->persistTask($core, $old, $dave);
        $done = $this->persistTask($core, $old, $dave);
        $archivedDone = $this->persistTask($core, $old, $dave, true);
        $otherTeam = $this->persistTask($platform, $old, $dave);
        $this->setTaskStatus($done, 'done');
        $this->setTaskStatus($archivedDone, 'done');
        $this->loginAs('dave@example.com');

        $this->dissociate($core, $old, ['replacementTaskTypeId' => $replacement->getId(), 'scope' => 'all']);

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', (string) $this->client->getResponse()->getContent());
        self::assertSame($replacement->getId(), $this->typeIdOf($todo));
        self::assertSame($replacement->getId(), $this->typeIdOf($done));
        self::assertSame($replacement->getId(), $this->typeIdOf($archivedDone));
        self::assertSame($old->getId(), $this->typeIdOf($otherTeam));
        self::assertSame([$replacement->getId()], $this->associatedTypeIds($core));
        self::assertSame([$old->getId()], $this->associatedTypeIds($platform));

        $this->client->request('GET', '/api/teams/'.$core->getId().'/task-types');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            [['taskType' => ['id' => $replacement->getId(), 'name' => $replacement->getName()], 'requiredApprovals' => 1, 'storyPointsRequired' => false]],
            $this->responseJson(),
        );
    }

    public function testScopeUnfinishedLeavesDoneTasksOnTheOldType(): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $dave);
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($team, $old);
        $this->persistAssociation($team, $replacement);
        $todo = $this->persistTask($team, $old, $dave);
        $inProgress = $this->persistTask($team, $old, $dave);
        $done = $this->persistTask($team, $old, $dave);
        $archivedTodo = $this->persistTask($team, $old, $dave, true);
        $archivedDone = $this->persistTask($team, $old, $dave, true);
        $this->setTaskStatus($inProgress, 'in_progress');
        $this->setTaskStatus($done, 'done');
        $this->setTaskStatus($archivedDone, 'done');
        $this->loginAs('dave@example.com');

        $this->dissociate($team, $old, ['replacementTaskTypeId' => $replacement->getId(), 'scope' => 'unfinished']);

        self::assertResponseStatusCodeSame(204);
        self::assertSame($replacement->getId(), $this->typeIdOf($todo));
        self::assertSame($replacement->getId(), $this->typeIdOf($inProgress));
        self::assertSame($replacement->getId(), $this->typeIdOf($archivedTodo));
        self::assertSame($old->getId(), $this->typeIdOf($done));
        self::assertSame($old->getId(), $this->typeIdOf($archivedDone));
        self::assertSame([$replacement->getId()], $this->associatedTypeIds($team));
    }

    public function testAValidBodyIsAcceptedWhenNoTaskUsesTheType(): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $dave);
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($team, $old);
        $this->persistAssociation($team, $replacement);
        $this->loginAs('dave@example.com');

        $this->dissociate($team, $old, ['replacementTaskTypeId' => $replacement->getId(), 'scope' => 'unfinished']);

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', (string) $this->client->getResponse()->getContent());
        self::assertSame([$replacement->getId()], $this->associatedTypeIds($team));
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null}>
     */
    public static function missingReassignments(): iterable
    {
        yield 'no body' => [null];
        yield 'empty object' => [[]];
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('missingReassignments')]
    public function testWithoutReassignmentTheDissociationIsRefused(?array $body): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $dave);
        $old = $this->persistType('Old');
        $other = $this->persistType('Other');
        $this->persistAssociation($team, $old);
        $this->persistAssociation($team, $other);
        $task = $this->persistTask($team, $old, $dave);
        $this->loginAs('dave@example.com');

        $this->dissociate($team, $old, $body);

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame($old->getId(), $this->typeIdOf($task));
        self::assertSame($this->sortedIds($old, $other), $this->associatedTypeIds($team));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidReplacements(): iterable
    {
        yield 'the dissociated type itself' => ['same'];
        yield 'type not associated with any team' => ['unassociated'];
        yield 'type associated with another team only' => ['other team'];
        yield 'soft-deleted type' => ['deleted'];
    }

    #[DataProvider('invalidReplacements')]
    public function testAnInvalidReplacementIsRejected(string $case): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $dave);
        $platform = $this->persistTeam('Platform', $dave);
        $old = $this->persistType('Old');
        $kept = $this->persistType('Kept');
        $this->persistAssociation($team, $old);
        $this->persistAssociation($team, $kept);
        $task = $this->persistTask($team, $old, $dave);
        $replacement = match ($case) {
            'same' => $old,
            'unassociated' => $this->persistType('Unassociated'),
            'other team' => $this->persistAssociation($platform, $this->persistType('Elsewhere'))->getTaskType(),
            'deleted' => $this->persistAssociation($team, $this->persistType('Deleted'))->getTaskType(),
        };
        if ('deleted' === $case) {
            $replacement->markAsDeleted();
            $this->entityManager()->flush();
        }
        $associationsBefore = $this->associatedTypeIds($team);
        $this->loginAs('dave@example.com');

        $this->dissociate($team, $old, ['replacementTaskTypeId' => $replacement->getId(), 'scope' => 'all']);

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame($old->getId(), $this->typeIdOf($task));
        self::assertSame($associationsBefore, $this->associatedTypeIds($team));
    }

    /**
     * Payloads built with the id of a valid replacement ("{replacement}").
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidPayloads(): iterable
    {
        yield 'missing scope' => [['replacementTaskTypeId' => '{replacement}']];
        yield 'null scope' => [['replacementTaskTypeId' => '{replacement}', 'scope' => null]];
        yield 'unknown scope' => [['replacementTaskTypeId' => '{replacement}', 'scope' => 'done']];
        yield 'scope without replacement' => [['scope' => 'all']];
        yield 'non-numeric replacement' => [['replacementTaskTypeId' => 'abc', 'scope' => 'all']];
        yield 'unknown replacement' => [['replacementTaskTypeId' => 999999999, 'scope' => 'all']];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidPayloads')]
    public function testAnInvalidPayloadIsRejected(array $payload): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $dave);
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($team, $old);
        $this->persistAssociation($team, $replacement);
        $task = $this->persistTask($team, $old, $dave);
        if ('{replacement}' === ($payload['replacementTaskTypeId'] ?? null)) {
            $payload['replacementTaskTypeId'] = $replacement->getId();
        }
        $this->loginAs('dave@example.com');

        $this->dissociate($team, $old, $payload);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($old->getId(), $this->typeIdOf($task));
        self::assertSame($this->sortedIds($old, $replacement), $this->associatedTypeIds($team));
    }

    public function testANonMemberCannotDissociateWithReassignment(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $alice);
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($team, $old);
        $this->persistAssociation($team, $replacement);
        $task = $this->persistTask($team, $old, $alice);
        $this->loginAs('dave@example.com');

        $this->dissociate($team, $old, ['replacementTaskTypeId' => $replacement->getId(), 'scope' => 'all']);

        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame($old->getId(), $this->typeIdOf($task));
        self::assertSame($this->sortedIds($old, $replacement), $this->associatedTypeIds($team));
    }

    public function testAnonymousCallsAreRejected(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core', $alice);
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($team, $old);
        $this->persistAssociation($team, $replacement);
        $task = $this->persistTask($team, $old, $alice);

        $this->dissociate($team, $old, ['replacementTaskTypeId' => $replacement->getId(), 'scope' => 'all']);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame($old->getId(), $this->typeIdOf($task));
        self::assertSame($this->sortedIds($old, $replacement), $this->associatedTypeIds($team));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownPathIds(): iterable
    {
        yield 'unknown team' => ['team'];
        yield 'unknown type' => ['type'];
    }

    #[DataProvider('unknownPathIds')]
    public function testUnknownIdsInThePathAreNotFound(string $unknown): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $dave);
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($team, $old);
        $this->persistAssociation($team, $replacement);
        $task = $this->persistTask($team, $old, $dave);
        $this->loginAs('dave@example.com');

        $this->client->jsonRequest(
            'DELETE',
            \sprintf('/api/teams/%d/task-types/%d', 'team' === $unknown ? 999999999 : $team->getId(), 'type' === $unknown ? 999999999 : $old->getId()),
            ['replacementTaskTypeId' => $replacement->getId(), 'scope' => 'all'],
        );

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame($old->getId(), $this->typeIdOf($task));
        self::assertSame($this->sortedIds($old, $replacement), $this->associatedTypeIds($team));
    }

    // ---------------------------------------------------------------- helpers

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

    /** No status setter yet: written in the database. */
    private function setTaskStatus(Task $task, string $status): void
    {
        static::getContainer()->get(Connection::class)->executeStatement('UPDATE task SET status = ? WHERE id = ?', [$status, $task->getId()]);
        $this->entityManager()->clear();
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
     * @return list<int>
     */
    private function sortedIds(TaskType ...$types): array
    {
        $ids = array_map(static fn (TaskType $type): int => (int) $type->getId(), $types);
        sort($ids);

        return $ids;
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
