<?php

namespace App\Tests\Functional\Confirmations;

use App\Entity\Sprint;
use App\Entity\Team;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 107: explicit confirmation flag required by the backend for the definitive operations,
 * even when the interface is bypassed.
 *
 * Contract (documented in docs/api.md):
 * - DELETE /api/tasks/{id}: body {"confirmed": true, "comment"?: string}. Physical deletion and
 *   archiving both require "confirmed": true (strict boolean). Without it (absent body, absent key,
 *   false, null, or a non-boolean such as "yes" or 1): 422 {"error"} whose message names the
 *   missing confirmation, and nothing is changed. The archiving comment is still mandatory.
 * - POST /api/teams/{id}/active-sprint/closing: body {"tasks": [...], "confirmed": true}. Without
 *   "confirmed": true: 422 {"error"} naming the missing confirmation; the sprint stays active and
 *   the tasks are unchanged.
 * - POST /api/teams/{id}/active-sprint/closing-validation stays read only and does not need the flag.
 */
final class ConfirmationFlagApiTest extends WebTestCase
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
     * Bodies without a valid confirmation flag. null: no body at all.
     *
     * @return iterable<string, array{array<string, mixed>|null}>
     */
    public static function unconfirmedDeletions(): iterable
    {
        yield 'no body' => [null];
        yield 'empty object' => [[]];
        yield 'confirmed false' => [['confirmed' => false]];
        yield 'confirmed null' => [['confirmed' => null]];
        yield 'confirmed as a string' => [['confirmed' => 'yes']];
        yield 'confirmed as an integer' => [['confirmed' => 1]];
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('unconfirmedDeletions')]
    public function testPhysicalDeletionWithoutConfirmationIsRefusedAndChangesNothing(?array $body): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($team, $type, $alice, 3.0, 0, [$alice]);
        $before = $this->snapshot($task);
        $this->loginAs('alice@example.com');

        $this->deleteTask((int) $task->getId(), $body);

        self::assertResponseStatusCodeSame(422);
        $this->assertNamesTheConfirmation();
        self::assertSame($before, $this->snapshot($task), 'A refused deletion changes no data.');
    }

    public function testPhysicalDeletionWithConfirmationDeletesTheTask(): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($team, $type, $alice, 3.0, 0);
        $id = (int) $task->getId();
        $this->loginAs('alice@example.com');

        $this->deleteTask($id, ['confirmed' => true]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM task WHERE id = ?', $id));
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('unconfirmedDeletions')]
    public function testArchivingWithACommentButWithoutConfirmationIsRefusedAndChangesNothing(?array $body): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $sprint = $this->persistSprint($team, 1, closed: true);
        $task = $this->persistTask($team, $type, $alice, 3.0, 0, sprint: $sprint);
        $before = $this->snapshot($task);
        $this->loginAs('alice@example.com');

        $this->deleteTask((int) $task->getId(), ['comment' => 'Duplicate of another task'] + ($body ?? []));

        self::assertResponseStatusCodeSame(422);
        $this->assertNamesTheConfirmation();
        self::assertSame($before, $this->snapshot($task), 'A refused archiving changes no data.');
        self::assertNull($this->connection()->fetchOne('SELECT archived_at FROM task WHERE id = ?', [$task->getId()]));
    }

    public function testArchivingWithConfirmationButWithoutCommentIsStillRefused(): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $sprint = $this->persistSprint($team, 1, closed: true);
        $task = $this->persistTask($team, $type, $alice, 3.0, 0, sprint: $sprint);
        $before = $this->snapshot($task);
        $this->loginAs('alice@example.com');

        $this->deleteTask((int) $task->getId(), ['confirmed' => true, 'comment' => '  ']);

        self::assertResponseStatusCodeSame(422);
        self::assertIsString($this->responseJson()['error'] ?? null);
        self::assertSame($before, $this->snapshot($task));
    }

    public function testArchivingWithConfirmationAndCommentArchivesTheTask(): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $sprint = $this->persistSprint($team, 1, closed: true);
        $task = $this->persistTask($team, $type, $alice, 3.0, 0, sprint: $sprint);
        $this->loginAs('alice@example.com');

        $this->deleteTask((int) $task->getId(), ['confirmed' => true, 'comment' => 'Duplicate of another task']);

        self::assertResponseStatusCodeSame(204);
        self::assertNotNull($this->connection()->fetchOne('SELECT archived_at FROM task WHERE id = ?', [$task->getId()]));
    }

    /**
     * Business refusals stay explicit (409 {"error"}) once confirmed.
     */
    public function testConfirmedDeletionOfATaskInAnActiveSprintIsStillRefused(): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $sprint = $this->persistSprint($team, 1);
        $task = $this->persistTask($team, $type, $alice, 3.0, 0, sprint: $sprint);
        $before = $this->snapshot($task);
        $this->loginAs('alice@example.com');

        $this->deleteTask((int) $task->getId(), ['confirmed' => true, 'comment' => 'Not needed']);

        self::assertResponseStatusCodeSame(409);
        $error = $this->responseJson()['error'] ?? null;
        self::assertIsString($error);
        self::assertNotSame('', trim($error));
        self::assertSame($before, $this->snapshot($task));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unconfirmedClosings(): iterable
    {
        yield 'no flag' => [[]];
        yield 'confirmed false' => [['confirmed' => false]];
        yield 'confirmed null' => [['confirmed' => null]];
        yield 'confirmed as a string' => [['confirmed' => 'true']];
        yield 'confirmed as an integer' => [['confirmed' => 1]];
    }

    /**
     * @param array<string, mixed> $flag
     */
    #[DataProvider('unconfirmedClosings')]
    public function testClosingWithoutConfirmationIsRefusedAndChangesNothing(array $flag): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $sprint = $this->persistSprint($team, 1);
        $task = $this->persistTask($team, $type, $alice, 3.0, 0, sprint: $sprint);
        $before = $this->snapshot($task);
        $occurrenceBefore = $this->occurrenceRow((int) $task->getId());
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/active-sprint/closing', ['tasks' => $this->validEntries((int) $task->getId())] + $flag);

        self::assertResponseStatusCodeSame(422);
        $this->assertNamesTheConfirmation();
        self::assertNull($this->activeSprintEndedAt($team), 'The sprint stays active.');
        self::assertSame($before, $this->snapshot($task));
        self::assertSame($occurrenceBefore, $this->occurrenceRow((int) $task->getId()), 'No closing value is recorded.');
    }

    public function testClosingWithConfirmationClosesTheSprint(): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $sprint = $this->persistSprint($team, 1);
        $task = $this->persistTask($team, $type, $alice, 3.0, 0, sprint: $sprint);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/active-sprint/closing', [
            'tasks' => $this->validEntries((int) $task->getId()),
            'confirmed' => true,
        ]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($sprint->getId(), $this->responseJson()['id'] ?? null);
        self::assertIsString($this->responseJson()['endedAt'] ?? null);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM sprint WHERE team_id = ? AND ended_at IS NULL', (int) $team->getId()));
    }

    public function testClosingValidationDoesNotNeedTheFlag(): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $sprint = $this->persistSprint($team, 1);
        $task = $this->persistTask($team, $type, $alice, 3.0, 0, sprint: $sprint);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/active-sprint/closing-validation', [
            'tasks' => $this->validEntries((int) $task->getId()),
        ]);

        self::assertResponseStatusCodeSame(200);
        self::assertTrue($this->responseJson()['canClose'] ?? null);
        self::assertNull($this->activeSprintEndedAt($team));
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function deleteTask(int $id, ?array $body): void
    {
        if (null === $body) {
            $this->client->request('DELETE', '/api/tasks/'.$id);
        } else {
            $this->client->jsonRequest('DELETE', '/api/tasks/'.$id, $body);
        }
    }

    /**
     * The refusal is explicit: a non-blank {"error"} that names the missing confirmation.
     */
    private function assertNamesTheConfirmation(): void
    {
        $error = $this->responseJson()['error'] ?? null;
        self::assertIsString($error, 'The refusal has an explicit {"error"} message.');
        self::assertMatchesRegularExpression('/confirm/i', $error, 'The refusal names the missing confirmation.');
    }

    /**
     * Valid closing entries of a To do task planned with 3 story points: nothing done, 3 remaining
     * (initial total unchanged, no comment needed).
     *
     * @return list<array<string, mixed>>
     */
    private function validEntries(int $taskId): array
    {
        return [['taskId' => $taskId, 'doneStoryPoints' => 0.0, 'remainingStoryPoints' => 3.0, 'comment' => 'Not started']];
    }

    /**
     * @return array<string, mixed>|false
     */
    private function occurrenceRow(int $taskId): array|false
    {
        return $this->connection()->fetchAssociative('SELECT * FROM sprint_occurrence WHERE task_id = ? ORDER BY id', [$taskId]);
    }

    private function activeSprintEndedAt(Team $team): ?\DateTimeImmutable
    {
        $this->entityManager()->clear();
        $active = $this->entityManager()->getRepository(Sprint::class)->findOneBy(['team' => $team->getId(), 'endedAt' => null]);
        self::assertInstanceOf(Sprint::class, $active);

        return $active->getEndedAt();
    }
}
