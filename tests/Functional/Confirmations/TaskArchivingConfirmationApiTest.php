<?php

namespace App\Tests\Functional\Confirmations;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 071: confirmation of the archiving of a task (DELETE /api/tasks/{id}, TASK 034).
 *
 * A task that took part in a sprint is archived, not deleted, and the archiving needs the
 * deletion comment as its explicit confirmation (422 {"error"} otherwise, nothing changed).
 * Refusals leave the task, its history and its sprint occurrences strictly unchanged.
 */
final class TaskArchivingConfirmationApiTest extends WebTestCase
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

    /**
     * @return iterable<string, array{array<string, mixed>|null}>
     */
    public static function missingConfirmations(): iterable
    {
        yield 'no body' => [null];
        yield 'empty object' => [[]];
        yield 'null comment' => [['comment' => null]];
        yield 'blank comment' => [['comment' => "  \n "]];
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('missingConfirmations')]
    public function testArchivingWithoutTheDeletionCommentIsRefusedAndChangesNothing(?array $body): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $sprint = $this->persistSprint($team, 1, closed: true);
        $task = $this->persistTask($team, $type, $alice, 3.0, 0, sprint: $sprint);
        $before = $this->snapshot($task);
        $this->loginAs('alice@example.com');

        if (null === $body) {
            $this->client->request('DELETE', '/api/tasks/'.$task->getId());
        } else {
            $this->client->jsonRequest('DELETE', '/api/tasks/'.$task->getId(), $body);
        }

        self::assertResponseStatusCodeSame(422);
        $error = $this->responseJson()['error'] ?? null;
        self::assertIsString($error);
        self::assertStringContainsString('comment', strtolower($error), 'The refusal names the missing deletion comment.');
        self::assertSame($before, $this->snapshot($task), 'A refused archiving changes no data.');
        self::assertNull($this->connection()->fetchOne('SELECT archived_at FROM task WHERE id = ?', [$task->getId()]));
    }

    public function testArchivingWithTheCommentArchivesTheTaskAndKeepsItsOccurrence(): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $sprint = $this->persistSprint($team, 1, closed: true);
        $task = $this->persistTask($team, $type, $alice, 3.0, 0, sprint: $sprint);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$task->getId(), ['comment' => 'Duplicate of another task', 'confirmed' => true]);

        self::assertResponseStatusCodeSame(204);
        self::assertNotNull($this->connection()->fetchOne('SELECT archived_at FROM task WHERE id = ?', [$task->getId()]));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM task WHERE id = ?', (int) $task->getId()), 'An archived task is kept, not physically deleted.');
        self::assertSame(1, $this->snapshot($task)['occurrences'], 'The sprint occurrence of the archived task is kept.');
    }

    public function testAnArchivedTaskCannotBeArchivedAgain(): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $sprint = $this->persistSprint($team, 1, closed: true);
        $task = $this->persistTask($team, $type, $alice, 3.0, 0, sprint: $sprint);
        $this->loginAs('alice@example.com');
        $this->client->jsonRequest('DELETE', '/api/tasks/'.$task->getId(), ['comment' => 'First archiving', 'confirmed' => true]);
        self::assertResponseStatusCodeSame(204);
        $before = $this->snapshot($task);

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$task->getId(), ['comment' => 'Second archiving']);

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame($before, $this->snapshot($task));
    }
}
