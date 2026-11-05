<?php

namespace App\Tests\Functional\Confirmations;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 071: confirmations of the blocking (TASK 041) and unblocking (TASK 042) operations.
 *
 * - Blocking needs its comment (the explicit confirmation of the consequence recorded in the
 *   history): without it, 422 and no blockage is recorded.
 * - Unblocking by a non-assignee needs the explicit choice ("self" or "replace_first"): without
 *   it, 409 code "assignment_choice_required" with the options, and nothing changes.
 * - With the choice, "replace_first" replaces the first assignee only (positive control).
 */
final class TaskBlockingConfirmationApiTest extends WebTestCase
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
    public static function missingBlockComments(): iterable
    {
        yield 'no body' => [null];
        yield 'empty object' => [[]];
        yield 'null comment' => [['comment' => null]];
        yield 'blank comment' => [['comment' => '   ']];
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('missingBlockComments')]
    public function testBlockingWithoutItsCommentIsRefusedAndRecordsNothing(?array $body): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $sprint = $this->persistSprint($team, 1);
        $task = $this->persistTask($team, $type, $alice, 3.0, 0, sprint: $sprint);
        $before = $this->snapshot($task);
        $this->loginAs('bob@example.com');

        if (null === $body) {
            $this->client->request('POST', '/api/tasks/'.$task->getId().'/block');
        } else {
            $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/block', $body);
        }

        self::assertResponseStatusCodeSame(422);
        self::assertIsString($this->responseJson()['error'] ?? null);
        self::assertSame($before, $this->snapshot($task), 'A refused blocking changes no data.');
    }

    public function testUnblockingByANonAssigneeWithoutChoiceAsksForTheChoiceAndChangesNothing(): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $this->register('carol@example.com', 'Carol');
        $sprint = $this->persistSprint($team, 1);
        $task = $this->persistTask($team, $type, $alice, 3.0, 0, assignees: [$bob], blockedBy: $alice, sprint: $sprint);
        $before = $this->snapshot($task);
        $this->loginAs('carol@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/unblock', []);

        self::assertResponseStatusCodeSame(409);
        $json = $this->responseJson();
        self::assertSame('assignment_choice_required', $json['code'] ?? null);
        self::assertSame(['self', 'replace_first'], $json['options'] ?? null);
        self::assertIsString($json['error'] ?? null);
        self::assertSame($before, $this->snapshot($task), 'Without the choice, the task stays blocked and the assignees stay.');
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM blockage WHERE task_id = ? AND unblocked_at IS NULL', (int) $task->getId()));
    }

    public function testUnblockingWithTheReplaceFirstChoiceReplacesOnlyTheFirstAssignee(): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $dave = $this->register('dave@example.com', 'Dave');
        $carol = $this->register('carol@example.com', 'Carol');
        $sprint = $this->persistSprint($team, 1);
        $task = $this->persistTask($team, $type, $alice, 3.0, 0, assignees: [$bob, $dave], blockedBy: $alice, sprint: $sprint);
        $this->loginAs('carol@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/unblock', ['assignment' => 'replace_first']);

        self::assertResponseStatusCodeSame(200);
        self::assertCount(2, $this->responseJson()['assignees']);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM blockage WHERE task_id = ? AND unblocked_at IS NULL', (int) $task->getId()));
        $assigneeIds = array_map('intval', $this->connection()->fetchFirstColumn('SELECT developer_id FROM task_assignment WHERE task_id = ? ORDER BY assigned_at, id', [$task->getId()]));
        self::assertNotContains((int) $bob->getId(), $assigneeIds, 'The first assignee is replaced.');
        self::assertContains((int) $dave->getId(), $assigneeIds, 'The other assignees are kept.');
        self::assertContains((int) $carol->getId(), $assigneeIds);
    }
}
