<?php

namespace App\Tests\Functional\TaskTypeGlobalDeletion;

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
 * TASK 025: global deletion of a task type with reassignment of all its tasks (HTTP API).
 * Any authenticated developer, member of the concerned teams or not; anonymous calls get the
 * JSON 401 of the firewall. Unknown AND soft-deleted types: 404 {"error"}.
 *
 * - GET /api/task-types/{id}/deletion-impact
 *     -> 200 {"taskCount": int, "teams": [{"id": int, "name": string, "archived": bool,
 *              "associated": bool, "taskCount": int}]}
 *        taskCount: every task using the type (all teams, all statuses, archived included);
 *        teams (TASK 128): the teams associated with the type OR having tasks of it (archived
 *        included), ordered by name then id, with whether each is associated with the type and
 *        its number of tasks of the type. Used by the UI to warn that all tasks will be affected
 *        and which teams receive the replacement.
 * - DELETE /api/task-types/{id} {"replacementTaskTypeId": int}
 *     -> 204 (empty body): every task of the type is moved to the replacement, the replacement
 *        is associated (default rules) with every concerned team missing it, the associations
 *        of the type are removed and the type is soft-deleted (logic and details:
 *        App\Service\TaskType\TaskTypeGlobalDeletion, see the integration tests).
 *     -> 422 {"error"} when the replacement is the type itself, unknown or soft-deleted;
 *        nothing changed.
 *   Without a body, the TASK 021 behaviour is kept (409 while associated or used).
 */
final class TaskTypeGlobalDeletionApiTest extends WebTestCase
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

    public function testAnonymousCallsAreRejected(): void
    {
        $creator = $this->register('creator@example.com');
        $team = $this->persistTeam('Core');
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($team, $old);
        $task = $this->persistTask($team, $old, $creator);

        $this->client->request('GET', '/api/task-types/'.$old->getId().'/deletion-impact');
        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());

        $this->client->jsonRequest('DELETE', '/api/task-types/'.$old->getId(), ['replacementTaskTypeId' => $replacement->getId(), 'confirmed' => true]);
        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());

        self::assertSame($old->getId(), $this->typeIdOf($task));
        self::assertSame([$old->getId()], $this->associatedTypeIds($team));
        self::assertTrue($this->isActive($old));
    }

    // ---------------------------------------------------------------- impact

    public function testDeletionImpactCountsEveryTaskAndListsTheConcernedTeams(): void
    {
        $alice = $this->login();
        $zulu = $this->persistTeam('Zulu');
        $alpha = $this->persistTeam('Alpha');
        $archived = $this->persistTeam('Mike', true);
        $tasksOnly = $this->persistTeam('Bravo');
        $old = $this->persistType('Old');
        $other = $this->persistType('Other');
        $this->persistAssociation($zulu, $old);
        $this->persistAssociation($alpha, $old);
        $this->persistAssociation($archived, $old);
        $this->persistAssociation($tasksOnly, $other);
        $this->persistTask($zulu, $old, $alice);
        $this->setTaskStatus($this->persistTask($alpha, $old, $alice), 'in_progress');
        $this->setTaskStatus($this->persistTask($alpha, $old, $alice, true), 'done');
        $this->persistTask($archived, $old, $alice, true);
        $this->persistTask($tasksOnly, $old, $alice);
        $this->persistTask($tasksOnly, $other, $alice);

        $this->client->request('GET', '/api/task-types/'.$old->getId().'/deletion-impact');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([
            'taskCount' => 5,
            'teams' => [
                ['id' => $alpha->getId(), 'name' => 'Alpha '.$this->suffix, 'archived' => false, 'associated' => true, 'taskCount' => 2],
                ['id' => $tasksOnly->getId(), 'name' => 'Bravo '.$this->suffix, 'archived' => false, 'associated' => false, 'taskCount' => 1],
                ['id' => $archived->getId(), 'name' => 'Mike '.$this->suffix, 'archived' => true, 'associated' => true, 'taskCount' => 1],
                ['id' => $zulu->getId(), 'name' => 'Zulu '.$this->suffix, 'archived' => false, 'associated' => true, 'taskCount' => 1],
            ],
        ], $this->responseJson());
    }

    public function testDeletionImpactOfAnUnusedType(): void
    {
        $type = $this->persistType('Unused');
        $this->login();

        $this->client->request('GET', '/api/task-types/'.$type->getId().'/deletion-impact');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['taskCount' => 0, 'teams' => []], $this->responseJson());
    }

    public function testDeletionImpactOfAnUnknownOrDeletedTypeIsNotFound(): void
    {
        $deleted = $this->persistType('Deleted');
        $deleted->markAsDeleted();
        $this->entityManager()->flush();
        $this->login();

        foreach (['999999999', (string) $deleted->getId()] as $id) {
            $this->client->request('GET', '/api/task-types/'.$id.'/deletion-impact');

            self::assertResponseStatusCodeSame(404, $id);
            self::assertArrayHasKey('error', $this->responseJson(), $id);
        }
    }

    // ---------------------------------------------------------------- deletion

    public function testAnyDeveloperDeletesAUsedTypeWithAReplacement(): void
    {
        // Alice is a member of none of the teams.
        $alice = $this->login();
        $core = $this->persistTeam('Core');
        $archived = $this->persistTeam('Archived', true);
        $tasksOnly = $this->persistTeam('Tasks only');
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($core, $old, 0, false);
        $this->persistAssociation($core, $replacement, 1, false);
        $this->persistAssociation($archived, $old);
        $todo = $this->persistTask($core, $old, $alice);
        $done = $this->persistTask($core, $old, $alice);
        $archivedTask = $this->persistTask($archived, $old, $alice, true);
        $orphan = $this->persistTask($tasksOnly, $old, $alice);
        $this->setTaskStatus($done, 'done');
        $oldId = $old->getId();

        $this->client->jsonRequest('DELETE', '/api/task-types/'.$oldId, ['replacementTaskTypeId' => $replacement->getId(), 'confirmed' => true]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', (string) $this->client->getResponse()->getContent());

        foreach ([$todo, $done, $archivedTask, $orphan] as $task) {
            self::assertSame($replacement->getId(), $this->typeIdOf($task));
        }
        self::assertSame('done', $this->connection()->fetchOne('SELECT status FROM task WHERE id = ?', [$done->getId()]));
        self::assertSame([$replacement->getId()], $this->associatedTypeIds($core));
        self::assertSame(['required_approvals' => 1, 'story_points_required' => false], $this->rules($core, $replacement));
        self::assertSame([$replacement->getId()], $this->associatedTypeIds($archived));
        self::assertSame(['required_approvals' => 2, 'story_points_required' => true], $this->rules($archived, $replacement));
        self::assertSame([$replacement->getId()], $this->associatedTypeIds($tasksOnly));
        self::assertSame(['required_approvals' => 2, 'story_points_required' => true], $this->rules($tasksOnly, $replacement));

        // Soft delete: row kept, gone from the active catalogue.
        $this->entityManager()->clear();
        $reloaded = $this->entityManager()->find(TaskType::class, $oldId);
        self::assertNotNull($reloaded);
        self::assertTrue($reloaded->isDeleted());

        $this->client->request('GET', '/api/task-types');
        self::assertResponseStatusCodeSame(200);
        $ids = array_column($this->responseJson(), 'id');
        self::assertNotContains($oldId, $ids);
        self::assertContains($replacement->getId(), $ids);

        $this->client->request('GET', '/api/task-types/'.$oldId);
        self::assertResponseStatusCodeSame(404);
    }

    public function testATypeOnlyAssociatedWithATeamIsDeletedWithAReplacement(): void
    {
        $this->login();
        $team = $this->persistTeam('Core');
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->persistAssociation($team, $old);

        $this->client->jsonRequest('DELETE', '/api/task-types/'.$old->getId(), ['replacementTaskTypeId' => $replacement->getId(), 'confirmed' => true]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame([$replacement->getId()], $this->associatedTypeIds($team));
        self::assertFalse($this->isActive($old));
    }

    public function testWithoutABodyAUsedTypeIsStillNotDeleted(): void
    {
        $alice = $this->login();
        $team = $this->persistTeam('Core');
        $old = $this->persistType('Old');
        $this->persistAssociation($team, $old);
        $task = $this->persistTask($team, $old, $alice);

        $this->client->jsonRequest('DELETE', '/api/task-types/'.$old->getId(), ['confirmed' => true]);

        self::assertResponseStatusCodeSame(409);
        self::assertSame($old->getId(), $this->typeIdOf($task));
        self::assertSame([$old->getId()], $this->associatedTypeIds($team));
        self::assertTrue($this->isActive($old));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidReplacements(): iterable
    {
        yield 'the deleted type itself' => ['same'];
        yield 'unknown type' => ['unknown'];
        yield 'soft-deleted type' => ['deleted'];
    }

    #[DataProvider('invalidReplacements')]
    public function testAnInvalidReplacementIsRejectedAndNothingChanges(string $case): void
    {
        $alice = $this->login();
        $team = $this->persistTeam('Core');
        $old = $this->persistType('Old');
        $this->persistAssociation($team, $old, 1, false);
        $task = $this->persistTask($team, $old, $alice);
        $replacementId = match ($case) {
            'same' => $old->getId(),
            'unknown' => 999999999,
            'deleted' => $this->persistDeletedType('Deleted')->getId(),
        };

        $this->client->jsonRequest('DELETE', '/api/task-types/'.$old->getId(), ['replacementTaskTypeId' => $replacementId, 'confirmed' => true]);

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $error = $this->responseJson()['error'] ?? null;
        self::assertIsString($error);
        self::assertNotSame('', trim($error));

        self::assertSame($old->getId(), $this->typeIdOf($task));
        self::assertSame([$old->getId()], $this->associatedTypeIds($team));
        self::assertSame(['required_approvals' => 1, 'story_points_required' => false], $this->rules($team, $old));
        self::assertTrue($this->isActive($old));
    }

    public function testDeletingAnUnknownOrDeletedTypeWithAReplacementIsNotFound(): void
    {
        $replacement = $this->persistType('Replacement');
        $deleted = $this->persistDeletedType('Deleted');
        $this->login();

        foreach (['999999999', (string) $deleted->getId()] as $id) {
            $this->client->jsonRequest('DELETE', '/api/task-types/'.$id, ['replacementTaskTypeId' => $replacement->getId(), 'confirmed' => true]);

            self::assertResponseStatusCodeSame(404, $id);
            self::assertArrayHasKey('error', $this->responseJson(), $id);
        }
    }

    // ---------------------------------------------------------------- helpers

    private function register(string $email): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, 'Developer', self::PASSWORD);
    }

    private function login(): Developer
    {
        $developer = $this->register('alice@example.com');

        $this->client->jsonRequest('POST', '/api/login', ['email' => 'alice@example.com', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);

        return $developer;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function persist(object $entity): object
    {
        $this->entityManager()->persist($entity);
        $this->entityManager()->flush();

        return $entity;
    }

    /** Names get a random suffix so that they never collide with seeded or other rows. */
    private function persistTeam(string $name, bool $archived = false): Team
    {
        $team = new Team($name.' '.$this->suffix);
        if ($archived) {
            $team->archive();
        }

        return $this->persist($team);
    }

    private function persistType(string $name): TaskType
    {
        return $this->persist(new TaskType($name.' '.$this->suffix));
    }

    private function persistDeletedType(string $name): TaskType
    {
        $type = $this->persistType($name);
        $type->markAsDeleted();
        $this->entityManager()->flush();

        return $type;
    }

    private function persistAssociation(Team $team, TaskType $type, int $requiredApprovals = 2, bool $storyPointsRequired = true): TeamTaskType
    {
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $association->changeStoryPointsRequired($storyPointsRequired);

        return $this->persist($association);
    }

    private function persistTask(Team $team, TaskType $type, Developer $creator, bool $archived = false): Task
    {
        $project = $this->persist(new Project('Project '.bin2hex(random_bytes(6))));
        $task = new Task('A task', $project, $team, $type, $creator);
        if ($archived) {
            $task->archive();
        }

        return $this->persist($task);
    }

    /** No status setter yet: written in the database. */
    private function setTaskStatus(Task $task, string $status): void
    {
        $this->connection()->executeStatement('UPDATE task SET status = ? WHERE id = ?', [$status, $task->getId()]);
    }

    private function typeIdOf(Task $task): int
    {
        return (int) $this->connection()->fetchOne('SELECT type_id FROM task WHERE id = ?', [$task->getId()]);
    }

    private function isActive(TaskType $type): bool
    {
        return 1 === (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM task_type WHERE id = ? AND deleted_at IS NULL', [$type->getId()]);
    }

    /**
     * @return list<int>
     */
    private function associatedTypeIds(Team $team): array
    {
        return array_map('intval', $this->connection()->fetchFirstColumn(
            'SELECT task_type_id FROM team_task_type WHERE team_id = ? ORDER BY task_type_id',
            [$team->getId()],
        ));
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
