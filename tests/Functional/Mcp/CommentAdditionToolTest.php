<?php

namespace App\Tests\Functional\Mcp;

use App\Domain\Task\TaskStatus;
use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Repository\AttachmentRepository;
use App\Repository\CommentRepository;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\McpTokenManager;
use App\Tests\Functional\Concurrency\ConcurrentCommit;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 067: adding a comment to a task through the MCP tool "add_comment".
 *
 * Called like a real agent: JSON-RPC "tools/call" on POST /mcp, with the personal MCP token of the
 * developer as Bearer token. Tool name "add_comment", arguments:
 *   {"id": int (required, task ID),
 *    "content": TipTap JSON document (required, with some text: a comment is never empty),
 *    "files": [{"name": string, "data": base64 string}] (optional)}
 *
 * - Each file is stored as an attachment of the new comment (context "comment"), in the given
 *   order, after the comment is created. No anonymization confirmation is asked (no MCP flag).
 *   Image or attachment nodes are refused in "content": a new comment owns no attachment yet, as in
 *   the API (TASK 030); the files are listed with the comment instead.
 *
 * structuredContent on success: the comment JSON of the API (CommentView keys: id, author, content,
 * attachments, sprintOccurrence, createdAt, updatedAt), author = the developer of the token.
 *
 * Rules:
 * - Any non-archived task can be commented by ID, whatever the teams of the developer, its
 *   assignees, its status (To do, In progress, Done), its blockage or its sprint. The comment never
 *   assigns the developer and never changes the status, the blockage or the assignees.
 * - A comment never changes the approvals of the task (no approval reset, even when Ready for work).
 * - The comment is kept in the history of the task (get_task "comments", oldest first).
 * - Unknown or archived task: tool error (isError = true) with the text "Task not found.", nothing
 *   is stored.
 * - Refusals (invalid rich text, empty content, invalid file data, unknown or forged arguments,
 *   missing ID) change nothing: either a JSON-RPC error (invalid parameters) or a tool error.
 * - Without a token the call is refused (401) before any tool runs.
 */
final class CommentAdditionToolTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';
    private const string TOOL = 'add_comment';
    private const string NOT_FOUND = 'Task not found.';
    private const string DATE = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}\+00:00$/';
    private const array COMMENT_KEYS = ['id', 'author', 'content', 'attachments', 'sprintOccurrence', 'createdAt', 'updatedAt'];

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ------------------------------------------------------------------ success

    public function testCommentIsAddedToAnExistingTaskByIdAndReturned(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $id = $this->persistTask($alice);

        $comment = $this->addComment($this->tokenOf($alice), $id, self::document('Looks good to me'));

        self::assertSame(self::COMMENT_KEYS, array_keys($comment));
        self::assertIsInt($comment['id']);
        self::assertSame(self::document('Looks good to me'), $comment['content']);
        self::assertSame([], $comment['attachments']);
        self::assertNull($comment['sprintOccurrence']);
        self::assertMatchesRegularExpression(self::DATE, $comment['createdAt']);
        self::assertMatchesRegularExpression(self::DATE, $comment['updatedAt']);

        $stored = $this->storedComment($comment['id']);
        self::assertSame($id, $stored->getTask()->getId());
        self::assertSame(self::document('Looks good to me'), $stored->getContent());
    }

    public function testTheCommentIsAttributedToTheDeveloperOfTheToken(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $id = $this->persistTask($alice);
        $this->addComment($this->tokenOf($bob), $id, self::document('From Bob'));

        $comment = $this->addComment($this->tokenOf($alice), $id, self::document('From Alice'));

        self::assertSame(['id' => $alice->getId(), 'name' => 'Alice', 'avatar' => null], $comment['author']);
        self::assertSame($alice->getId(), $this->storedComment($comment['id'])->getAuthor()->getId());
    }

    /**
     * Arguments: status, blocked, sprint ('active', 'closed' or null), assignees ('none', 'self' or 'other').
     *
     * @return iterable<string, array{TaskStatus, bool, string|null, string}>
     */
    public static function taskStates(): iterable
    {
        yield 'unassigned to do' => [TaskStatus::ToDo, false, null, 'none'];
        yield 'to do assigned to another developer' => [TaskStatus::ToDo, false, null, 'other'];
        yield 'in progress assigned to another developer' => [TaskStatus::InProgress, false, null, 'other'];
        yield 'in progress assigned to the developer' => [TaskStatus::InProgress, false, null, 'self'];
        yield 'done' => [TaskStatus::Done, false, null, 'self'];
        yield 'blocked' => [TaskStatus::InProgress, true, null, 'other'];
        yield 'in an active sprint' => [TaskStatus::InProgress, false, 'active', 'other'];
        yield 'in a closed sprint' => [TaskStatus::Done, false, 'closed', 'none'];
    }

    /**
     * No assignment is required: the comment is accepted whatever the state of the task, the
     * assignees, the blockage and the sprint, and changes none of them (the developer is not added).
     */
    #[DataProvider('taskStates')]
    public function testNoAssignmentIsRequiredAndTheTaskStateIsUnchanged(TaskStatus $status, bool $blocked, ?string $sprint, string $assignees): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $assigned = match ($assignees) {
            'self' => [$alice],
            'other' => [$bob],
            default => [],
        };
        $id = $this->persistTask($alice, status: $status, assignees: $assigned, blocked: $blocked, sprint: $sprint);

        $comment = $this->addComment($this->tokenOf($alice), $id, self::document('Comment anyway'));

        self::assertSame(self::document('Comment anyway'), $comment['content']);
        $this->assertTaskState($id, $status, $blocked, array_map(static fn (Developer $d): int => (int) $d->getId(), $assigned));
    }

    public function testTaskOfAnotherTeamIsCommentableByADeveloperWhoIsNotMember(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $id = $this->persistTask($bob, team: $this->newTeam($bob));

        $comment = $this->addComment($this->tokenOf($alice), $id, self::document('Cross-team remark'));

        self::assertSame($alice->getId(), $comment['author']['id']);
        self::assertSame($id, $this->storedComment($comment['id'])->getTask()->getId());
    }

    /**
     * Same rich text capabilities as the interface: the document is stored as sent (never rewritten).
     */
    public function testRichContentIsStoredAsSent(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $id = $this->persistTask($alice);
        $document = [
            'type' => 'doc',
            'content' => [
                ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Findings']]],
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Bold', 'marks' => [['type' => 'bold']]],
                    ['type' => 'text', 'text' => ' and '],
                    ['type' => 'text', 'text' => 'a link', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.com/doc']]]],
                    ['type' => 'hardBreak'],
                    ['type' => 'text', 'text' => 'mail', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'mailto:dev@example.com']]]],
                ]],
                ['type' => 'bulletList', 'content' => [
                    ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'item']]]]],
                ]],
                ['type' => 'orderedList', 'content' => [
                    ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'first']]]]],
                ]],
                ['type' => 'blockquote', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'quoted']]]]],
                ['type' => 'codeBlock', 'content' => [['type' => 'text', 'text' => 'echo 1;']]],
                ['type' => 'horizontalRule'],
            ],
        ];

        $comment = $this->addComment($this->tokenOf($alice), $id, $document);

        self::assertSame($document, $comment['content']);
        self::assertSame($document, $this->storedComment($comment['id'])->getContent());
    }

    // ------------------------------------------------------------------ files

    public function testFilesAreStoredAsAttachmentsOfTheCommentWithoutAnyAnonymizationConfirmation(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $id = $this->persistTask($alice);
        $files = [
            ['name' => 'logs.txt', 'data' => base64_encode("some logs\n")],
            ['name' => 'screen.png', 'data' => base64_encode("\x89PNG\r\n\x1a\nbinary")],
        ];

        $comment = $this->addComment($this->tokenOf($alice), $id, self::document('See attached'), $files);

        self::assertCount(2, $comment['attachments']);
        self::assertSame(['logs.txt', 'screen.png'], array_map(static fn (array $a): string => $a['originalName'], $comment['attachments']));
        self::assertSame(['comment', 'comment'], array_map(static fn (array $a): string => $a['context'], $comment['attachments']));
        self::assertSame(['id', 'originalName', 'mimeType', 'size', 'context', 'uploadedBy', 'createdAt', 'url'], array_keys($comment['attachments'][0]));
        self::assertSame($alice->getId(), $comment['attachments'][0]['uploadedBy']['id']);

        $stored = $this->storedComment($comment['id']);
        $attachments = static::getContainer()->get(AttachmentRepository::class)->findByComment($stored);
        self::assertCount(2, $attachments);
        $storage = static::getContainer()->get(AttachmentStorage::class);
        self::assertSame("some logs\n", $storage->read($attachments[0]));
        self::assertSame("\x89PNG\r\n\x1a\nbinary", $storage->read($attachments[1]));
        self::assertSame([], $this->directAttachments($id), 'Comment files are not direct attachments of the task.');
    }

    public function testInvalidFileDataIsRefusedAndNothingIsStored(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $id = $this->persistTask($alice);

        $message = $this->callTool($this->tokenOf($alice), [
            'id' => $id,
            'content' => self::document('With a broken file'),
            'files' => [['name' => 'broken.bin', 'data' => '%%% not base64 %%%']],
        ]);

        $this->assertRefused($message);
        self::assertSame([], $this->commentsOf($id), 'No comment may be left behind.');
        self::assertSame(0, $this->attachmentCount());
    }

    // ------------------------------------------------------------------ approvals and history

    public function testTheCommentDoesNotChangeTheApprovalsEvenWhenReadyForWork(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $id = $this->persistTask($alice, requiredApprovals: 1, approvers: [$bob]);

        $this->addComment($this->tokenOf($alice), $id, self::document('Comment only'), [
            ['name' => 'notes.txt', 'data' => base64_encode('notes')],
        ]);

        $this->entityManager()->clear();
        $task = $this->entityManager()->find(Task::class, $id);
        self::assertSame(1, $task->countApprovals());
        self::assertTrue($task->hasApprovalFrom($this->managed($bob)));
        self::assertFalse($task->hasApprovalFrom($this->managed($alice)));
    }

    public function testTheCommentIsKeptInTheHistoryOfTheTaskOldestFirst(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $id = $this->persistTask($alice);

        $first = $this->addComment($this->tokenOf($alice), $id, self::document('First from Alice'));
        $second = $this->addComment($this->tokenOf($bob), $id, self::document('Second from Bob'));

        $task = $this->getTask($this->tokenOf($carol), $id);
        self::assertSame([$first['id'], $second['id']], array_map(static fn (array $c): int => $c['id'], $task['comments']));
        self::assertSame('Alice', $task['comments'][0]['author']['name']);
        self::assertSame(self::document('First from Alice'), $task['comments'][0]['content']);
        self::assertSame('Bob', $task['comments'][1]['author']['name']);
    }

    // ------------------------------------------------------------------ unknown or archived tasks

    /**
     * @return iterable<string, array{bool}>
     */
    public static function missingTasks(): iterable
    {
        yield 'archived task' => [true];
        yield 'unknown task' => [false];
    }

    #[DataProvider('missingTasks')]
    public function testUnknownOrArchivedTaskIsNotFoundAndNothingIsStored(bool $archived): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $id = $archived ? $this->persistTask($alice, archived: true) : 2_147_483_000;

        $message = $this->callTool($this->tokenOf($alice), ['id' => $id, 'content' => self::document('Lost')]);

        $this->assertToolRefused($message, self::NOT_FOUND);
        if ($archived) {
            self::assertSame([], $this->commentsOf($id));
        }
    }

    /**
     * TASK 154: a task deleted, or archived, after the tool read it (while it waited for the lock
     * of the task) is not found, like an unknown or archived task; nothing is stored.
     *
     * @return iterable<string, array{string}>
     */
    public static function concurrentChanges(): iterable
    {
        yield 'deleted' => ['DELETE FROM task WHERE id = ?'];
        yield 'archived' => ['UPDATE task SET archived_at = NOW() WHERE id = ?'];
    }

    #[DataProvider('concurrentChanges')]
    public function testATaskDeletedOrArchivedAfterItWasReadIsNotFound(string $change): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $id = $this->persistTask($alice);
        $token = $this->tokenOf($alice);
        // Same kernel and EntityManager for every request: the listener of the test stays registered.
        $this->client->disableReboot();
        $this->entityManager()->clear();
        $race = ConcurrentCommit::afterLoad($this->entityManager(), Task::class, $id, static function (Connection $connection) use ($change, $id): void {
            $connection->executeStatement($change, [$id]);
        });

        $message = $this->callTool($token, ['id' => $id, 'content' => self::document('Too late')]);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the call.');
        $this->assertToolRefused($message, self::NOT_FOUND);
        self::assertSame(0, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM comment WHERE task_id = ?', [$id]));
    }

    // ------------------------------------------------------------------ refusals on content

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidContents(): iterable
    {
        yield 'blank text only' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => "  \n "]]]]]];
        yield 'empty document' => [['type' => 'doc', 'content' => []]];
        yield 'root not a doc' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Not a document']]]];
        yield 'node type not allowed' => [['type' => 'doc', 'content' => [['type' => 'script', 'content' => [['type' => 'text', 'text' => 'x']]]]]];
        yield 'javascript link' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'x', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]]]]]]]];
        yield 'heading level out of range' => [['type' => 'doc', 'content' => [['type' => 'heading', 'attrs' => ['level' => 9], 'content' => [['type' => 'text', 'text' => 'x']]]]]];
        yield 'image of an unknown attachment' => [['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['attachmentId' => 2_147_483_000]]]]];
        yield 'attachment node of an unknown attachment' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'attachment', 'attrs' => ['attachmentId' => 2_147_483_000]]]]]]];
    }

    /**
     * @param array<string, mixed> $content
     */
    #[DataProvider('invalidContents')]
    public function testInvalidRichContentIsRefusedAndNothingIsStored(array $content): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $id = $this->persistTask($alice);

        $message = $this->callTool($this->tokenOf($alice), ['id' => $id, 'content' => $content]);

        $this->assertRefused($message);
        self::assertSame([], $this->commentsOf($id));
    }

    // ------------------------------------------------------------------ arguments and authentication

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidArguments(): iterable
    {
        yield 'id missing' => [['content' => ['type' => 'doc', 'content' => []]]];
        yield 'id not an integer' => [['id' => 'abc', 'content' => ['type' => 'doc']]];
        yield 'content missing' => [['id' => 1]];
        yield 'author forged' => [['id' => 1, 'content' => ['type' => 'doc'], 'author' => 2]];
        yield 'anonymized flag not accepted' => [['id' => 1, 'content' => ['type' => 'doc'], 'anonymized' => true]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidArguments')]
    public function testInvalidArgumentsAreRefusedAndNothingIsStored(array $arguments): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $id = $this->persistTask($alice);
        if (isset($arguments['id']) && 1 === $arguments['id']) {
            $arguments['id'] = $id;
        }

        $message = $this->callTool($this->tokenOf($alice), $arguments);

        $this->assertRefused($message);
        self::assertSame([], $this->commentsOf($id));
    }

    public function testCallWithoutTokenIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $id = $this->persistTask($alice);

        $this->send($this->message(1, 'initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'kanbai-test', 'version' => '1.0.0'],
        ]));

        self::assertResponseStatusCodeSame(401);
        self::assertSame([], $this->commentsOf($id));
    }

    // ------------------------------------------------------------------ helpers: calls

    /**
     * Adds the comment and asserts the success of the call; returns the structuredContent.
     *
     * @param array<mixed>                       $content TipTap JSON document
     * @param list<array{name: string, data: string}>|null $files
     *
     * @return array<string, mixed>
     */
    private function addComment(string $token, int $id, array $content, ?array $files = null): array
    {
        $arguments = ['id' => $id, 'content' => $content];
        if (null !== $files) {
            $arguments['files'] = $files;
        }

        $message = $this->callTool($token, $arguments);

        self::assertArrayHasKey('result', $message, 'The tool call must succeed: '.json_encode($message));
        self::assertFalse($message['result']['isError'] ?? false, 'The tool must not report an error: '.json_encode($message));
        self::assertArrayHasKey('structuredContent', $message['result']);
        self::assertIsArray($message['result']['structuredContent']);

        return $message['result']['structuredContent'];
    }

    /**
     * A refusal is a JSON-RPC error or a tool error; in both cases nothing is stored.
     *
     * @param array<string, mixed> $message
     */
    private function assertRefused(array $message): void
    {
        $refused = \array_key_exists('error', $message)
            || true === ($message['result']['isError'] ?? false);
        self::assertTrue($refused, 'The call must be refused: '.json_encode($message));
        self::assertArrayNotHasKey('structuredContent', $message['result'] ?? []);
    }

    /**
     * @param array<string, mixed> $message
     */
    private function assertToolRefused(array $message, string $reason): void
    {
        self::assertArrayHasKey('result', $message, 'A refusal is a tool error result, not a JSON-RPC error.');
        self::assertTrue($message['result']['isError'] ?? false, 'The refusal must be reported as a tool error.');
        self::assertSame($reason, $message['result']['content'][0]['text'] ?? null);
        self::assertArrayNotHasKey('structuredContent', $message['result']);
    }

    /**
     * @return array<string, mixed>
     */
    private function getTask(string $token, int $id): array
    {
        $message = $this->callGetTask($token, $id);

        self::assertArrayHasKey('result', $message);
        self::assertFalse($message['result']['isError'] ?? false, 'get_task must not report an error.');

        return $message['result']['structuredContent'];
    }

    /**
     * @return array<string, mixed>
     */
    private function callGetTask(string $token, int $id): array
    {
        return $this->callTool($token, ['id' => $id], 'get_task');
    }

    /**
     * Handshake (initialize, initialized notification), then the single tools/call.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed> the JSON-RPC message answering the call (id 2)
     */
    private function callTool(string $token, array $arguments, string $tool = self::TOOL): array
    {
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];

        $this->send($this->message(1, 'initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'kanbai-test', 'version' => '1.0.0'],
        ]), $headers);
        self::assertResponseIsSuccessful();

        $sessionId = $this->client->getResponse()->headers->get('Mcp-Session-Id');
        if (null !== $sessionId) {
            $headers['HTTP_MCP_SESSION_ID'] = $sessionId;
        }

        $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $headers);

        $this->send($this->message(2, 'tools/call', [
            'name' => $tool,
            'arguments' => [] === $arguments ? new \stdClass() : $arguments,
        ]), $headers);

        foreach ($this->responseMessages() as $message) {
            if (($message['id'] ?? null) === 2) {
                return $message;
            }
        }

        self::fail('No JSON-RPC response with id 2.');
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function message(int $id, string $method, array $params): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params];
    }

    /**
     * @param array<string, mixed>  $message
     * @param array<string, string> $server
     */
    private function send(array $message, array $server = []): void
    {
        $this->client->request(
            'POST',
            '/mcp',
            [],
            [],
            $server + [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json, text/event-stream',
            ],
            json_encode($message, \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function responseMessages(): array
    {
        $content = trim((string) $this->client->getResponse()->getContent());

        if (str_starts_with($content, '{')) {
            return [json_decode($content, true, 512, \JSON_THROW_ON_ERROR)];
        }

        $messages = [];
        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            if (str_starts_with($line, 'data:')) {
                $messages[] = json_decode(trim(substr($line, \strlen('data:'))), true, 512, \JSON_THROW_ON_ERROR);
            }
        }

        return $messages;
    }

    // ------------------------------------------------------------------ helpers: state

    private function assertTaskState(int $id, TaskStatus $status, bool $blocked, array $assigneeIds): void
    {
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Task::class, $id);
        self::assertNotNull($stored, 'The task must still exist.');
        self::assertSame($status, $stored->getStatus(), 'The status must be unchanged.');
        self::assertSame($blocked, $stored->isBlocked(), 'The blocked flag must be unchanged.');
        self::assertSame($assigneeIds, array_map(static fn (Developer $d): int => (int) $d->getId(), $stored->getAssignees()), 'The assignees must be unchanged.');
    }

    private function storedComment(int $id): Comment
    {
        $this->entityManager()->clear();
        $comment = $this->entityManager()->find(Comment::class, $id);
        self::assertNotNull($comment, 'The comment must be stored.');

        return $comment;
    }

    /**
     * @return list<Comment>
     */
    private function commentsOf(int $taskId): array
    {
        $this->entityManager()->clear();
        $task = $this->entityManager()->find(Task::class, $taskId);

        return null === $task ? [] : static::getContainer()->get(CommentRepository::class)->findByTask($task);
    }

    /**
     * @return list<Attachment>
     */
    private function directAttachments(int $taskId): array
    {
        $this->entityManager()->clear();
        $task = $this->entityManager()->find(Task::class, $taskId);

        return null === $task ? [] : static::getContainer()->get(AttachmentRepository::class)->findDirectByTask($task);
    }

    private function attachmentCount(): int
    {
        return (int) $this->entityManager()->createQueryBuilder()
            ->select('COUNT(a.id)')
            ->from(Attachment::class, 'a')
            ->getQuery()
            ->getSingleScalarResult();
    }

    // ------------------------------------------------------------------ helpers: fixtures

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($this->suffix.'-'.$email, $name, self::PASSWORD);
    }

    private function tokenOf(Developer $developer): string
    {
        /** @var McpTokenManager $tokens */
        $tokens = static::getContainer()->get(McpTokenManager::class);

        return $tokens->reveal($developer);
    }

    private function newTeam(Developer ...$members): Team
    {
        $team = new Team('Comment team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        foreach ($members as $member) {
            $team->addMember($this->managed($member));
        }
        $this->entityManager()->persist($team);
        $this->entityManager()->flush();

        return $team;
    }

    /**
     * A task (given status, blocked, archived, assignees in that order, approvals given by $approvers,
     * planned in a sprint: $sprint is 'active', 'closed' or null). Its team requires $requiredApprovals.
     *
     * @param list<Developer> $assignees
     * @param list<Developer> $approvers
     */
    private function persistTask(
        Developer $creator,
        ?Team $team = null,
        TaskStatus $status = TaskStatus::ToDo,
        array $assignees = [],
        bool $blocked = false,
        bool $archived = false,
        ?string $sprint = null,
        int $requiredApprovals = 0,
        array $approvers = [],
    ): int {
        $em = $this->entityManager();
        $team ??= $this->newTeam();
        $type = new TaskType('Comment type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $project = new Project('Comment project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($this->managedTeam($team), $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $task = new Task('Commented task', $project, $this->managedTeam($team), $type, $this->managed($creator));
        $task->setBacklogPosition(0);
        $task->setStoryPoints(5.0);

        foreach ([$type, $association, $project, $task] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        $task->moveToStatus($status);
        foreach ($approvers as $approver) {
            $task->approve($this->managed($approver));
        }
        foreach ($assignees as $assignee) {
            $task->assign($this->managed($assignee));
        }
        if ($blocked) {
            $task->block($this->managed($creator), 'Waiting for the API');
        }
        if ($archived) {
            $task->archive($this->managed($creator), 'Archived for the test');
        }
        $em->flush();

        if (null !== $sprint) {
            $occurrenceSprint = new Sprint($this->managedTeam($team), 1, 'Sprint '.$this->suffix.' '.bin2hex(random_bytes(3)));
            if ('closed' === $sprint) {
                $occurrenceSprint->close();
            }
            $em->persist($occurrenceSprint);
            $em->flush();
            $em->persist(SprintOccurrence::planned($occurrenceSprint, $task, 5.0));
            $em->flush();
        }

        $id = (int) $task->getId();
        $em->clear();

        return $id;
    }

    private function managed(Developer $developer): Developer
    {
        $managed = $this->entityManager()->find(Developer::class, $developer->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function managedTeam(Team $team): Team
    {
        $managed = $this->entityManager()->find(Team::class, $team->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
