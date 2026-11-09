<?php

namespace App\Tests\Functional\Mcp;

use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Attachment\AttachmentStorage;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 105 (from TASK 062): reading an attachment through the MCP tool "get_attachment", with the
 * MCP token only (the download URL /api/attachments/{id} stays behind the session firewall).
 *
 * Tool "get_attachment", argument {"id": int (required, attachment ID)}; closed input schema.
 * structuredContent on success: the attachment JSON of the API (AttachmentView: id, originalName,
 * mimeType, size, context, uploadedBy, createdAt, url) plus "data", the file content in base64.
 *
 * Same access rules as get_task: any attachment (contexts task, description, dod, comment) of a
 * task that exists and is not archived, whatever the teams of the developer. An unknown attachment
 * or an attachment of an archived task gives the tool error "Attachment not found.". Reading
 * changes nothing.
 */
final class AttachmentRetrievalToolTest extends WebTestCase
{
    use McpToolCallTrait;
    use TestStorageDirectoryTrait;

    private const string TOOL = 'get_attachment';
    private const string NOT_FOUND = 'Attachment not found.';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        self::wipeStorageDirectory();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ success

    public function testADirectAttachmentIsReadWithItsContentInBase64(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($bob);
        $bytes = "Some notes\n\x00\xffbinary";
        $attachment = $this->storage()->storeForTask($task, $this->managed($bob), 'notes.txt', $bytes);

        $result = $this->callToolSuccessfully($this->tokenOf($alice), self::TOOL, ['id' => $attachment->getId()]);

        self::assertSame($attachment->getId(), $result['id']);
        self::assertSame('notes.txt', $result['originalName']);
        self::assertSame($attachment->getMimeType(), $result['mimeType']);
        self::assertSame(\strlen($bytes), $result['size']);
        self::assertSame('task', $result['context']);
        self::assertSame($bob->getId(), $result['uploadedBy']['id']);
        self::assertSame(base64_encode($bytes), $result['data']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function contexts(): iterable
    {
        yield 'description' => ['description'];
        yield 'dod' => ['dod'];
        yield 'comment' => ['comment'];
    }

    #[DataProvider('contexts')]
    public function testAttachmentsOfEveryContextAreReadable(string $context): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $bytes = "\x89PNG\r\n\x1a\n".$context;
        $attachment = match ($context) {
            'description' => $this->storage()->storeForDescription($task, $this->managed($alice), 'schema.png', $bytes),
            'dod' => $this->storage()->storeForDod($task, $this->managed($alice), 'schema.png', $bytes),
            default => $this->storage()->storeForComment($this->persistComment($task, $alice), $this->managed($alice), 'schema.png', $bytes),
        };

        $result = $this->callToolSuccessfully($this->tokenOf($alice), self::TOOL, ['id' => $attachment->getId()]);

        self::assertSame($context, $result['context']);
        self::assertSame(base64_encode($bytes), $result['data']);
    }

    public function testAnAttachmentListedByGetTaskCanBeReadWithTheMcpTokenOnly(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $this->storage()->storeForTask($task, $this->managed($alice), 'report.txt', 'report');
        $this->entityManager()->clear();
        $token = $this->tokenOf($alice);

        $detail = $this->callToolSuccessfully($token, 'get_task', ['id' => $task->getId()]);
        self::assertCount(1, $detail['attachments']);
        $result = $this->callToolSuccessfully($token, self::TOOL, ['id' => $detail['attachments'][0]['id']]);

        self::assertSame('report.txt', $result['originalName']);
        self::assertSame(base64_encode('report'), $result['data']);
    }

    // ------------------------------------------------------------------ not found

    public function testUnknownAttachmentIsNotFound(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');

        $message = $this->callTool($this->tokenOf($alice), self::TOOL, ['id' => 2_147_483_000]);

        $this->assertToolRefused($message, self::NOT_FOUND);
    }

    public function testAttachmentOfAnArchivedTaskIsNotFound(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $attachment = $this->storage()->storeForTask($task, $this->managed($alice), 'secret.txt', 'secret');
        $task->archive($this->managed($alice), 'Archived for the test');
        $this->entityManager()->flush();

        $message = $this->callTool($this->tokenOf($alice), self::TOOL, ['id' => $attachment->getId()]);

        $this->assertToolRefused($message, self::NOT_FOUND);
    }

    // ------------------------------------------------------------------ arguments and authentication

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidArguments(): iterable
    {
        yield 'id missing' => [[]];
        yield 'id not an integer' => [['id' => 'abc']];
        yield 'task id instead' => [['taskId' => 1]];
        yield 'extra argument' => [['id' => 1, 'developerId' => 1]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidArguments')]
    public function testInvalidArgumentsAreRefused(array $arguments): void
    {
        $alice = $this->register('alice@example.com', 'Alice');

        $this->assertRefused($this->callTool($this->tokenOf($alice), self::TOOL, $arguments));
    }

    public function testCallWithoutTokenIsRefused(): void
    {
        $this->sendMcp($this->rpcMessage(1, 'initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'kanbai-test', 'version' => '1.0.0'],
        ]));

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheToolIsListed(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->tokenOf($alice)];
        $this->sendMcp($this->rpcMessage(1, 'initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'kanbai-test', 'version' => '1.0.0'],
        ]), $headers);
        $sessionId = $this->client->getResponse()->headers->get('Mcp-Session-Id');
        if (null !== $sessionId) {
            $headers['HTTP_MCP_SESSION_ID'] = $sessionId;
        }
        $this->sendMcp(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $headers);
        $this->sendMcp($this->rpcMessage(2, 'tools/list', new \stdClass()), $headers);

        $tools = [];
        foreach ($this->mcpResponseMessages() as $message) {
            if (($message['id'] ?? null) === 2) {
                $tools = $message['result']['tools'] ?? [];
            }
        }
        $tool = array_values(array_filter($tools, static fn (array $t): bool => self::TOOL === $t['name']))[0] ?? null;

        self::assertNotNull($tool, 'get_attachment must be listed.');
        self::assertSame(['id'], $tool['inputSchema']['required'] ?? null);
        self::assertFalse($tool['inputSchema']['additionalProperties'] ?? true, 'The input schema must be closed.');
    }

    // ------------------------------------------------------------------ helpers

    private function storage(): AttachmentStorage
    {
        return static::getContainer()->get(AttachmentStorage::class);
    }

    /** A task of a team the creator is not a member of (no team rule for reading). */
    private function persistTask(Developer $creator): Task
    {
        $em = $this->entityManager();
        $team = new Team('Attachment team '.$this->suffix);
        $type = new TaskType('Attachment type '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $project = new Project('Attachment project '.$this->suffix);
        $task = new Task('Task with files', $project, $team, $type, $this->managed($creator));
        foreach ([$team, $type, $association, $project, $task] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        return $task;
    }

    private function persistComment(Task $task, Developer $author): Comment
    {
        $comment = new Comment($task, $this->managed($author), self::textDocument('See the file'));
        $this->entityManager()->persist($comment);
        $this->entityManager()->flush();

        return $comment;
    }
}
