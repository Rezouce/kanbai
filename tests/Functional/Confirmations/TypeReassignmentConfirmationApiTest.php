<?php

namespace App\Tests\Functional\Confirmations;

use App\Domain\Task\TaskStatus;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 071: confirmations of the reassignment of tasks when a type is removed (TASK 025) or
 * dissociated from a team (TASK 024).
 *
 * - Deleting a type used by tasks without a replacement is refused (409): the type stays, and
 *   every task keeps its type.
 * - Dissociating a type used by the team's tasks without a replacement is refused (409).
 * - A replacement without its scope ("all" or "unfinished") is refused (422): the scope is the
 *   explicit choice of the user, it is never assumed.
 * - With the replacement and the scope, the reassignment is done (positive controls).
 */
final class TypeReassignmentConfirmationApiTest extends WebTestCase
{
    use ConfirmationFixtures;

    protected function setUp(): void
    {
        $this->bootConfirmationClient();
    }

    protected function tearDown(): void
    {
        $this->removeConfirmationTemporaryFiles();
        parent::tearDown();
    }

    public function testDeletingATypeUsedByTasksWithoutReplacementIsRefusedAndChangesNothing(): void
    {
        [$team, $old] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($team, $old, $alice, 3.0);
        $before = $this->snapshot($task);
        $this->loginAs('alice@example.com');

        $this->client->request('DELETE', '/api/task-types/'.$old->getId());

        self::assertResponseStatusCodeSame(409);
        self::assertIsString($this->responseJson()['error'] ?? null);
        self::assertSame(1, $this->countTypeRows($old), 'The type is not deleted.');
        self::assertSame($before, $this->snapshot($task));
        self::assertSame($old->getId(), $this->typeIdOf($task));
    }

    public function testDeletingATypeWithAReplacementMovesAllItsTasksAndDeletesIt(): void
    {
        [$team, $old] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $replacement = new TaskType('Replacement '.$this->unique());
        $this->entityManager()->persist($replacement);
        $this->entityManager()->flush();
        $task = $this->persistTask($team, $old, $alice, 3.0);
        $done = $this->persistTask($team, $old, $alice, 2.0, 1);
        $this->setDone($done);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('DELETE', '/api/task-types/'.$old->getId(), ['replacementTaskTypeId' => $replacement->getId(), 'confirmed' => true]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->countTypeRows($old));
        self::assertSame($replacement->getId(), $this->typeIdOf($task));
        self::assertSame($replacement->getId(), $this->typeIdOf($done), 'Done tasks are reassigned too.');
    }

    public function testDissociatingATypeUsedByTheTeamWithoutReplacementIsRefusedAndChangesNothing(): void
    {
        [$team, $old] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($team, $old, $alice, 3.0);
        $before = $this->snapshot($task);
        $this->loginAs('alice@example.com');

        $this->joinTeam($team, $alice);
        $this->client->request('DELETE', '/api/teams/'.$team->getId().'/task-types/'.$old->getId());

        self::assertResponseStatusCodeSame(409);
        self::assertIsString($this->responseJson()['error'] ?? null);
        self::assertContains($old->getId(), $this->associatedTypeIds($team), 'The type stays associated with the team.');
        self::assertSame($before, $this->snapshot($task));
    }

    public function testDissociatingWithAReplacementButWithoutScopeIsRefusedAndChangesNothing(): void
    {
        [$team, $old] = $this->newTeam();
        $replacement = new TaskType('Replacement '.$this->unique());
        $this->entityManager()->persist($replacement);
        $this->associate($team, $replacement);
        $this->entityManager()->flush();
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($team, $old, $alice, 3.0);
        $before = $this->snapshot($task);
        $this->loginAs('alice@example.com');

        $this->joinTeam($team, $alice);
        $this->client->jsonRequest('DELETE', '/api/teams/'.$team->getId().'/task-types/'.$old->getId(), ['replacementTaskTypeId' => $replacement->getId()]);

        self::assertResponseStatusCodeSame(422);
        // The DTO validation names the missing field in the message (framework body, no "error" key).
        self::assertStringContainsStringIgnoringCase('scope', (string) $this->client->getResponse()->getContent());
        self::assertContains($old->getId(), $this->associatedTypeIds($team));
        self::assertSame($before, $this->snapshot($task));
    }

    public function testDissociatingWithReplacementAndUnfinishedScopeReassignsOnlyTheUnfinishedTasks(): void
    {
        [$team, $old] = $this->newTeam();
        $replacement = new TaskType('Replacement '.$this->unique());
        $this->entityManager()->persist($replacement);
        $this->associate($team, $replacement);
        $this->entityManager()->flush();
        $alice = $this->register('alice@example.com', 'Alice');
        $todo = $this->persistTask($team, $old, $alice, 3.0);
        $done = $this->persistTask($team, $old, $alice, 2.0, 1);
        $this->setDone($done);
        $this->loginAs('alice@example.com');

        $this->joinTeam($team, $alice);
        $this->client->jsonRequest('DELETE', '/api/teams/'.$team->getId().'/task-types/'.$old->getId(), ['replacementTaskTypeId' => $replacement->getId(), 'scope' => 'unfinished']);

        self::assertResponseStatusCodeSame(204);
        self::assertNotContains($old->getId(), $this->associatedTypeIds($team));
        self::assertSame($replacement->getId(), $this->typeIdOf($todo));
        self::assertSame($old->getId(), $this->typeIdOf($done), 'The Done task keeps its type when the scope excludes it.');
    }

    private function setDone(Task $task): void
    {
        $this->connection()->executeStatement('UPDATE task SET status = ? WHERE id = ?', [TaskStatus::Done->value, $task->getId()]);
    }

    private function countTypeRows(TaskType $type): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM task_type WHERE id = ? AND deleted_at IS NULL', [$type->getId()]);
    }

    private function typeIdOf(Task $task): int
    {
        return (int) $this->connection()->fetchOne('SELECT type_id FROM task WHERE id = ?', [$task->getId()]);
    }

    /**
     * @return list<int>
     */
    private function associatedTypeIds(Team $team): array
    {
        return array_map('intval', $this->connection()->fetchFirstColumn('SELECT task_type_id FROM team_task_type WHERE team_id = ? ORDER BY task_type_id', [$team->getId()]));
    }
}
