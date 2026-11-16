<?php

namespace App\Tests\Functional\Confirmations;

use App\Entity\TaskType;
use App\Entity\Team;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 155: the backend requires the explicit confirmation flag for the irreversible
 * operations of the team and type screens, even when the interface is bypassed (decision
 * recorded in Kanbai.md §15).
 *
 * Contract (documented in docs/api.md):
 * - DELETE /api/teams/{id}: body {"confirmed": true}. Without the strict boolean true (absent
 *   body, absent key, false, null, "yes", 1): 422 {"error"} naming the missing confirmation; the
 *   team is kept. Business refusals (409: sprint or tasks) are checked first.
 * - DELETE /api/task-types/{id}, plain deletion or with {"replacementTaskTypeId"}: same flag,
 *   same 422; the type is kept and no task is moved. Business refusals (409 in use, 422 invalid
 *   replacement) are checked first.
 * - Archiving a team stays reversible (reactivation) and does not need the flag.
 */
final class TeamAndTypeDeletionConfirmationApiTest extends WebTestCase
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
    public static function unconfirmedBodies(): iterable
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
    #[DataProvider('unconfirmedBodies')]
    public function testDeletingATeamWithoutConfirmationIsRefusedAndKeepsTheTeam(?array $body): void
    {
        $team = $this->bareTeam();
        $this->register('alice@example.com', 'Alice');
        $this->loginAs('alice@example.com');

        $this->delete('/api/teams/'.$team->getId(), $body);

        self::assertResponseStatusCodeSame(422);
        $this->assertNamesTheConfirmation();
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM team WHERE id = ?', (int) $team->getId()), 'The team is kept.');
    }

    public function testDeletingATeamWithConfirmationDeletesIt(): void
    {
        $team = $this->bareTeam();
        $this->register('alice@example.com', 'Alice');
        $this->loginAs('alice@example.com');

        $this->delete('/api/teams/'.$team->getId(), ['confirmed' => true]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM team WHERE id = ?', (int) $team->getId()));
    }

    public function testBusinessRefusalOfATeamDeletionComesBeforeTheConfirmation(): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $this->persistTask($team, $type, $alice, 3.0);
        $this->loginAs('alice@example.com');

        $this->delete('/api/teams/'.$team->getId(), null);

        self::assertResponseStatusCodeSame(409);
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM team WHERE id = ?', (int) $team->getId()));
    }

    public function testArchivingATeamDoesNotNeedTheFlag(): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $this->persistTask($team, $type, $alice, 3.0);
        $this->loginAs('alice@example.com');

        $this->client->request('POST', '/api/teams/'.$team->getId().'/archive');

        self::assertResponseStatusCodeSame(200);
        self::assertTrue($this->responseJson()['archived'] ?? null);
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('unconfirmedBodies')]
    public function testDeletingAnUnusedTypeWithoutConfirmationIsRefusedAndKeepsTheType(?array $body): void
    {
        $type = $this->bareType();
        $this->register('alice@example.com', 'Alice');
        $this->loginAs('alice@example.com');

        $this->delete('/api/task-types/'.$type->getId(), $body);

        self::assertResponseStatusCodeSame(422);
        $this->assertNamesTheConfirmation();
        self::assertSame(1, $this->countLiveTypes($type), 'The type is kept.');
    }

    public function testDeletingAnUnusedTypeWithConfirmationDeletesIt(): void
    {
        $type = $this->bareType();
        $this->register('alice@example.com', 'Alice');
        $this->loginAs('alice@example.com');

        $this->delete('/api/task-types/'.$type->getId(), ['confirmed' => true]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->countLiveTypes($type));
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('unconfirmedBodies')]
    public function testDeletingATypeWithReassignmentWithoutConfirmationIsRefusedAndMovesNothing(?array $body): void
    {
        [$team, $old] = $this->newTeam();
        $replacement = $this->bareType();
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($team, $old, $alice, 3.0);
        $before = $this->snapshot($task);
        $this->loginAs('alice@example.com');

        $this->delete('/api/task-types/'.$old->getId(), ['replacementTaskTypeId' => $replacement->getId()] + ($body ?? []));

        self::assertResponseStatusCodeSame(422);
        $this->assertNamesTheConfirmation();
        self::assertSame(1, $this->countLiveTypes($old), 'The type is kept.');
        self::assertSame($before, $this->snapshot($task), 'No task is moved.');
        self::assertSame((int) $old->getId(), (int) $this->connection()->fetchOne('SELECT type_id FROM task WHERE id = ?', [$task->getId()]));
    }

    public function testDeletingATypeWithReassignmentAndConfirmationMovesTheTasks(): void
    {
        [$team, $old] = $this->newTeam();
        $replacement = $this->bareType();
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($team, $old, $alice, 3.0);
        $this->loginAs('alice@example.com');

        $this->delete('/api/task-types/'.$old->getId(), ['replacementTaskTypeId' => $replacement->getId(), 'confirmed' => true]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->countLiveTypes($old));
        self::assertSame((int) $replacement->getId(), (int) $this->connection()->fetchOne('SELECT type_id FROM task WHERE id = ?', [$task->getId()]));
    }

    public function testBusinessRefusalOfATypeDeletionComesBeforeTheConfirmation(): void
    {
        [$team, $old] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $this->persistTask($team, $old, $alice);
        $this->loginAs('alice@example.com');

        // Still used by a task, no replacement: 409 even without the flag.
        $this->delete('/api/task-types/'.$old->getId(), null);
        self::assertResponseStatusCodeSame(409);

        // Invalid replacement (the type itself): 422 with the business message, not the confirmation.
        $this->delete('/api/task-types/'.$old->getId(), ['replacementTaskTypeId' => $old->getId()]);
        self::assertResponseStatusCodeSame(422);
        $error = $this->responseJson()['error'] ?? null;
        self::assertIsString($error);
        // The type name contains "Confirm": check the flag name instead of the word.
        self::assertStringNotContainsString('"confirmed"', $error);
        self::assertSame(1, $this->countLiveTypes($old));
    }

    private function bareTeam(): Team
    {
        $team = new Team('Bare team '.$this->unique());
        $this->entityManager()->persist($team);
        $this->entityManager()->flush();

        return $team;
    }

    private function bareType(): TaskType
    {
        $type = new TaskType('Bare type '.$this->unique());
        $this->entityManager()->persist($type);
        $this->entityManager()->flush();

        return $type;
    }

    private function countLiveTypes(TaskType $type): int
    {
        return $this->countRows('SELECT COUNT(*) FROM task_type WHERE id = ? AND deleted_at IS NULL', (int) $type->getId());
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function delete(string $url, ?array $body): void
    {
        if (null === $body) {
            $this->client->request('DELETE', $url);
        } else {
            $this->client->jsonRequest('DELETE', $url, $body);
        }
    }

    /**
     * The refusal is explicit: a non-blank {"error"} that names the missing confirmation.
     */
    private function assertNamesTheConfirmation(): void
    {
        $error = $this->responseJson()['error'] ?? null;
        self::assertIsString($error, 'The refusal has an explicit {"error"} message.');
        // Case sensitive: the fixture names ("Confirm team ...") must not satisfy it.
        self::assertStringContainsString('confirmed', $error, 'The refusal names the missing confirmation flag.');
    }
}
