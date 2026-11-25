<?php

namespace App\Tests\Functional\Mcp;

use App\Entity\Attachment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Repository\AttachmentRepository;
use App\Service\Attachment\AttachmentStorage;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 105 (from TASK 064): "create_task" accepts files, with the same capabilities as the interface.
 *
 * Scope decision (parity with the interface): new optional argument
 *   "files": [{"name": string, "data": base64 string}]  (items closed: no other key)
 * An "image" or "attachment" node of the description or of the DoD references a file by its 0-based
 * index in "files" with the attribute "fileIndex" (integer) instead of "attachmentId". In the same
 * transaction as the task:
 * - a file referenced by the description becomes an attachment of context "description", a file
 *   referenced by the DoD an attachment of context "dod", a file referenced nowhere a direct
 *   attachment of the task (context "task"); uploaded by the developer of the token, without any
 *   anonymization confirmation; a file referenced by both documents is stored once per context (two
 *   attachments, contexts "description" and "dod"), each document getting the id of its own;
 * - each reference is rewritten as {"attachmentId": <id of the new attachment>} (the "fileIndex"
 *   attribute is removed, the other attributes are kept as sent);
 * - the same rich text validator as the interface checks the final documents.
 * Refusals (nothing created: no task, no attachment row, no stored file): an index out of range or not
 * a non-negative integer, invalid base64,
 * an "attachmentId" reference (a new task owns no attachment), an unknown key in a file.
 * The DoD stays required with some non-blank text: an image alone is not a DoD. TASK 068 is kept:
 * the DoD cannot be changed after the creation (no tool for it).
 */
final class TaskCreationFilesTest extends WebTestCase
{
    use McpToolCallTrait;
    use TestStorageDirectoryTrait;

    private const string TOOL = 'create_task';
    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\x00\x01\x00\x00\x05\x00\x01\r\n-\xb4\x00\x00\x00\x00IEND\xaeB`\x82";

    private KernelBrowser $client;
    private string $suffix;
    private string $title;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
        $this->title = 'Task with files '.$this->suffix;
    }

    protected function tearDown(): void
    {
        self::wipeStorageDirectory();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ success

    public function testFilesReferencedByTheDescriptionAndTheDodBecomeAttachmentsOfTheirContext(): void
    {
        [$token, $team, $type, $project, $alice] = $this->givenCore();
        $description = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'The screen:']]],
            ['type' => 'image', 'attrs' => ['fileIndex' => 0, 'alt' => 'Login screen']],
        ]];
        $dod = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'The checklist passes: '],
                ['type' => 'attachment', 'attrs' => ['fileIndex' => 1]],
            ]],
        ]];
        $files = [
            ['name' => 'screen.png', 'data' => base64_encode(self::PNG)],
            ['name' => 'checklist.txt', 'data' => base64_encode("- login\n- logout\n")],
        ];

        $created = $this->callToolSuccessfully($token, self::TOOL, $this->arguments($team, $type, $project, [
            'description' => $description,
            'dod' => $dod,
            'files' => $files,
        ]));

        $attachments = $this->directAttachments($created['id']);
        self::assertCount(2, $attachments);
        [$screen, $checklist] = $attachments;
        self::assertSame('description', $screen->getContext()->value);
        self::assertSame('screen.png', $screen->getOriginalName());
        self::assertSame('dod', $checklist->getContext()->value);
        self::assertSame('checklist.txt', $checklist->getOriginalName());
        self::assertSame($alice->getId(), $screen->getUploadedBy()->getId());
        self::assertSame(self::PNG, $this->storage()->read($screen));
        self::assertSame("- login\n- logout\n", $this->storage()->read($checklist));

        $expectedDescription = $description;
        $expectedDescription['content'][1]['attrs'] = ['alt' => 'Login screen', 'attachmentId' => $screen->getId()];
        $expectedDod = $dod;
        $expectedDod['content'][0]['content'][1]['attrs'] = ['attachmentId' => $checklist->getId()];

        $stored = $this->storedTask($created['id']);
        $this->assertSameDocument($expectedDescription, $stored->getDescription());
        $this->assertSameDocument($expectedDod, $stored->getDod());
        $this->assertSameDocument($expectedDescription, $created['description']);
        $this->assertSameDocument($expectedDod, $created['dod']);
    }

    public function testTheCreatedTaskExposesItsAttachmentsThroughGetTaskAndGetAttachment(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();

        $created = $this->callToolSuccessfully($token, self::TOOL, $this->arguments($team, $type, $project, [
            'description' => ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['fileIndex' => 0]]]],
            'files' => [['name' => 'screen.png', 'data' => base64_encode(self::PNG)]],
        ]));

        $detail = $this->callToolSuccessfully($token, 'get_task', ['id' => $created['id']]);
        self::assertCount(1, $detail['attachments']);
        self::assertSame('description', $detail['attachments'][0]['context']);
        self::assertSame($detail['attachments'][0]['id'], $detail['description']['content'][0]['attrs']['attachmentId']);

        $file = $this->callToolSuccessfully($token, 'get_attachment', ['id' => $detail['attachments'][0]['id']]);
        self::assertSame(base64_encode(self::PNG), $file['data']);
    }

    public function testAFileReferencedNowhereIsADirectAttachmentOfTheTask(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();

        $created = $this->callToolSuccessfully($token, self::TOOL, $this->arguments($team, $type, $project, [
            'files' => [['name' => 'logs.txt', 'data' => base64_encode("some logs\n")]],
        ]));

        $attachments = $this->directAttachments($created['id']);
        self::assertCount(1, $attachments);
        self::assertSame('task', $attachments[0]->getContext()->value);
        self::assertSame('logs.txt', $attachments[0]->getOriginalName());
        self::assertSame("some logs\n", $this->storage()->read($attachments[0]));
        $this->assertSameDocument(self::textDocument('The login test passes.'), $this->storedTask($created['id'])->getDod());
    }

    public function testTheSameFileMayBeReferencedTwiceInOneDocument(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();

        $created = $this->callToolSuccessfully($token, self::TOOL, $this->arguments($team, $type, $project, [
            'description' => ['type' => 'doc', 'content' => [
                ['type' => 'image', 'attrs' => ['fileIndex' => 0]],
                ['type' => 'paragraph', 'content' => [['type' => 'attachment', 'attrs' => ['fileIndex' => 0]]]],
            ]],
            'files' => [['name' => 'screen.png', 'data' => base64_encode(self::PNG)]],
        ]));

        $attachments = $this->directAttachments($created['id']);
        self::assertCount(1, $attachments);
        $description = $this->storedTask($created['id'])->getDescription();
        self::assertSame($attachments[0]->getId(), $description['content'][0]['attrs']['attachmentId']);
        self::assertSame($attachments[0]->getId(), $description['content'][1]['content'][0]['attrs']['attachmentId']);
    }

    public function testAFileReferencedByTheDescriptionAndTheDodIsStoredOncePerContext(): void
    {
        [$token, $team, $type, $project, $alice] = $this->givenCore();
        $description = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Current screen:']]],
            ['type' => 'image', 'attrs' => ['fileIndex' => 0, 'alt' => 'Before']],
        ]];
        $dod = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'The screen no longer looks like this:']]],
            ['type' => 'image', 'attrs' => ['fileIndex' => 0]],
            ['type' => 'paragraph', 'content' => [['type' => 'attachment', 'attrs' => ['fileIndex' => 0]]]],
        ]];
        $filesBefore = $this->storedFileCount();

        $created = $this->callToolSuccessfully($token, self::TOOL, $this->arguments($team, $type, $project, [
            'description' => $description,
            'dod' => $dod,
            'files' => [['name' => 'screen.png', 'data' => base64_encode(self::PNG)]],
        ]));

        $attachments = $this->directAttachments($created['id']);
        self::assertCount(2, $attachments);
        [$inDescription, $inDod] = $attachments;
        self::assertSame('description', $inDescription->getContext()->value);
        self::assertSame('dod', $inDod->getContext()->value);
        self::assertNotSame($inDescription->getId(), $inDod->getId());
        foreach ($attachments as $attachment) {
            self::assertSame('screen.png', $attachment->getOriginalName());
            self::assertSame($alice->getId(), $attachment->getUploadedBy()->getId());
            self::assertSame(self::PNG, $this->storage()->read($attachment));
        }
        self::assertSame($filesBefore + 2, $this->storedFileCount(), 'One stored file per context.');

        $expectedDescription = $description;
        $expectedDescription['content'][1]['attrs'] = ['alt' => 'Before', 'attachmentId' => $inDescription->getId()];
        $expectedDod = $dod;
        $expectedDod['content'][1]['attrs'] = ['attachmentId' => $inDod->getId()];
        $expectedDod['content'][2]['content'][0]['attrs'] = ['attachmentId' => $inDod->getId()];

        $stored = $this->storedTask($created['id']);
        $this->assertSameDocument($expectedDescription, $stored->getDescription());
        $this->assertSameDocument($expectedDod, $stored->getDod());
        $this->assertSameDocument($expectedDescription, $created['description']);
        $this->assertSameDocument($expectedDod, $created['dod']);
    }

    public function testASharedFileNextToOtherFilesKeepsEachFileInItsContexts(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();
        $imageAt = static fn (int $index): array => ['type' => 'image', 'attrs' => ['fileIndex' => $index]];

        $created = $this->callToolSuccessfully($token, self::TOOL, $this->arguments($team, $type, $project, [
            'description' => ['type' => 'doc', 'content' => [$imageAt(0), $imageAt(1)]],
            'dod' => ['type' => 'doc', 'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Done when both match.']]],
                $imageAt(1),
                $imageAt(2),
            ]],
            'files' => [
                ['name' => 'a.png', 'data' => base64_encode(self::PNG)],
                ['name' => 'shared.png', 'data' => base64_encode(self::PNG)],
                ['name' => 'c.png', 'data' => base64_encode(self::PNG)],
                ['name' => 'logs.txt', 'data' => base64_encode("logs\n")],
            ],
        ]));

        $contexts = array_map(
            static fn (Attachment $attachment): string => $attachment->getOriginalName().':'.$attachment->getContext()->value,
            $this->directAttachments($created['id']),
        );
        self::assertSame(['a.png:description', 'shared.png:description', 'shared.png:dod', 'c.png:dod', 'logs.txt:task'], $contexts);
    }

    public function testARefusalAfterStoringASharedFileLeavesNoStoredFile(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();
        $filesBefore = $this->storedFileCount();

        // The documents are validated once the files are stored: the invalid node of the DoD is refused then.
        $message = $this->callTool($token, self::TOOL, $this->arguments($team, $type, $project, [
            'description' => ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['fileIndex' => 0]]]],
            'dod' => ['type' => 'doc', 'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Same file']]],
                ['type' => 'image', 'attrs' => ['fileIndex' => 0]],
                ['type' => 'script', 'content' => [['type' => 'text', 'text' => 'x']]],
            ]],
            'files' => [['name' => 'screen.png', 'data' => base64_encode(self::PNG)]],
        ]));

        $this->assertRefused($message);
        $this->assertNothingCreated($team);
        self::assertSame($filesBefore, $this->storedFileCount(), 'No file may be left in the storage.');
    }

    public function testWithoutFilesTheCreationIsUnchanged(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();

        $created = $this->callToolSuccessfully($token, self::TOOL, $this->arguments($team, $type, $project, ['files' => []]));

        self::assertSame([], $this->directAttachments($created['id']));
    }

    // ------------------------------------------------------------------ the DoD stays non-empty

    public function testADodWithAnImageOnlyIsRefused(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();

        $message = $this->callTool($token, self::TOOL, $this->arguments($team, $type, $project, [
            'dod' => ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['fileIndex' => 0]]]],
            'files' => [['name' => 'screen.png', 'data' => base64_encode(self::PNG)]],
        ]));

        $this->assertRefused($message);
        $this->assertNothingCreated($team);
    }

    // ------------------------------------------------------------------ refusals

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidFileArguments(): iterable
    {
        $png = ['name' => 'screen.png', 'data' => base64_encode(self::PNG)];
        $imageAt = static fn (mixed $index): array => ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['fileIndex' => $index]]]];

        yield 'index out of range' => [['description' => $imageAt(1), 'files' => [$png]]];
        yield 'index without any file' => [['description' => $imageAt(0)]];
        yield 'negative index' => [['description' => $imageAt(-1), 'files' => [$png]]];
        yield 'index not an integer' => [['description' => $imageAt('0'), 'files' => [$png]]];
        yield 'index out of range in the DoD' => [['dod' => ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Done when '], ['type' => 'attachment', 'attrs' => ['fileIndex' => 3]]]],
        ]], 'files' => [$png]]];
        yield 'shared file, index out of range in the DoD' => [[
            'description' => $imageAt(0),
            'dod' => ['type' => 'doc', 'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Same file']]],
                ['type' => 'image', 'attrs' => ['fileIndex' => 0]],
                ['type' => 'image', 'attrs' => ['fileIndex' => 1]],
            ]],
            'files' => [$png],
        ]];
        yield 'shared file with invalid base64' => [[
            'description' => $imageAt(0),
            'dod' => ['type' => 'doc', 'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Same file']]],
                ['type' => 'image', 'attrs' => ['fileIndex' => 0]],
            ]],
            'files' => [['name' => 'broken.png', 'data' => '%%% not base64 %%%']],
        ]];
        yield 'shared file next to an attachment id reference' => [[
            'description' => $imageAt(0),
            'dod' => ['type' => 'doc', 'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Same file']]],
                ['type' => 'image', 'attrs' => ['fileIndex' => 0]],
                ['type' => 'image', 'attrs' => ['attachmentId' => 1]],
            ]],
            'files' => [$png],
        ]];
        yield 'invalid base64' => [['description' => $imageAt(0), 'files' => [['name' => 'broken.png', 'data' => '%%% not base64 %%%']]]];
        yield 'invalid base64 of an unreferenced file' => [['files' => [['name' => 'broken.bin', 'data' => '%%% not base64 %%%']]]];
        yield 'reference to an existing attachment id' => [['description' => ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['attachmentId' => 1]]]], 'files' => [$png]]];
        yield 'file with a forged context' => [['files' => [$png + ['context' => 'dod']]]];
        yield 'file with an anonymized flag' => [['files' => [$png + ['anonymized' => true]]]];
        yield 'file without data' => [['files' => [['name' => 'screen.png']]]];
        yield 'invalid rich text around a valid reference' => [['description' => ['type' => 'doc', 'content' => [
            ['type' => 'image', 'attrs' => ['fileIndex' => 0]],
            ['type' => 'script', 'content' => [['type' => 'text', 'text' => 'x']]],
        ]], 'files' => [$png]]];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('invalidFileArguments')]
    public function testInvalidFilesOrReferencesAreRefusedAndNothingIsCreated(array $overrides): void
    {
        [$token, $team, $type, $project] = $this->givenCore();
        $filesBefore = $this->storedFileCount();

        $message = $this->callTool($token, self::TOOL, $this->arguments($team, $type, $project, $overrides));

        $this->assertRefused($message);
        $this->assertNothingCreated($team);
        self::assertSame($filesBefore, $this->storedFileCount(), 'No file may be left in the storage.');
    }

    public function testABusinessRefusalAfterTheFilesStoresNothing(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();
        $otherType = new TaskType('Not associated '.$this->suffix);
        $this->entityManager()->persist($otherType);
        $this->entityManager()->flush();
        $filesBefore = $this->storedFileCount();

        $message = $this->callTool($token, self::TOOL, $this->arguments($team, $otherType, $project, [
            'description' => ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['fileIndex' => 0]]]],
            'files' => [['name' => 'screen.png', 'data' => base64_encode(self::PNG)]],
        ]));

        $this->assertRefused($message);
        $this->assertNothingCreated($team);
        self::assertSame($filesBefore, $this->storedFileCount());
    }

    public function testTheInputSchemaDeclaresTheFiles(): void
    {
        [$token] = $this->givenCore();
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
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

        self::assertNotNull($tool);
        self::assertArrayHasKey('files', $tool['inputSchema']['properties'] ?? []);
        self::assertNotContains('files', $tool['inputSchema']['required'] ?? [], 'files is optional.');
        self::assertContains('dod', $tool['inputSchema']['required'] ?? [], 'The DoD stays required.');
        self::assertFalse($tool['inputSchema']['additionalProperties'] ?? true);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Team (Alice member), type (associated, 1 approval), project and token of Alice.
     *
     * @return array{0: string, 1: Team, 2: TaskType, 3: Project, 4: Developer}
     */
    private function givenCore(): array
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = new Team('Files team '.$this->suffix);
        $team->addMember($alice);
        $type = new TaskType('Files type '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(1);
        $project = new Project('Files project '.$this->suffix);
        foreach ([$team, $type, $association, $project] as $entity) {
            $this->entityManager()->persist($entity);
        }
        $this->entityManager()->flush();

        return [$this->tokenOf($alice), $team, $type, $project, $alice];
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function arguments(Team $team, TaskType $type, Project $project, array $overrides = []): array
    {
        return array_replace([
            'title' => $this->title,
            'teamId' => $team->getId(),
            'typeId' => $type->getId(),
            'projectId' => $project->getId(),
            'dod' => self::textDocument('The login test passes.'),
        ], $overrides);
    }

    private function assertNothingCreated(Team $team): void
    {
        $this->entityManager()->clear();
        $repository = $this->entityManager()->getRepository(Task::class);

        self::assertSame(0, $repository->count(['team' => $team->getId()]), 'No task must be created in the team.');
        self::assertSame(0, $repository->count(['title' => $this->title]), 'No task must be created with this title.');
    }

    private function storedTask(int $id): Task
    {
        $this->entityManager()->clear();
        $task = $this->entityManager()->find(Task::class, $id);
        self::assertNotNull($task);

        return $task;
    }

    /**
     * @return list<Attachment> contexts task, description and dod, in creation order
     */
    private function directAttachments(int $taskId): array
    {
        $task = $this->storedTask($taskId);

        return static::getContainer()->get(AttachmentRepository::class)->findDirectByTask($task);
    }

    private function storage(): AttachmentStorage
    {
        return static::getContainer()->get(AttachmentStorage::class);
    }

    private function storedFileCount(): int
    {
        $directory = self::storageDirectory();
        if (!is_dir($directory)) {
            return 0;
        }

        $count = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * Same document, attribute order aside (the rewritten attributes may be in any order).
     *
     * @param array<mixed>|null $expected
     * @param array<mixed>|null $actual
     */
    private function assertSameDocument(?array $expected, ?array $actual): void
    {
        self::assertSame(self::sorted($expected), self::sorted($actual));
    }

    private static function sorted(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sorted(...), $value);
    }
}
