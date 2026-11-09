<?php

namespace App\Tests\Functional\Mcp;

use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Repository\AttachmentRepository;
use App\Repository\CommentRepository;
use App\Service\Attachment\AttachmentStorage;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 105 (from TASK 067): the "content" of "add_comment" may reference its "files", so that an
 * MCP comment has the same rich content as in the interface (images and attachment nodes).
 *
 * An "image" or "attachment" node references a file by its 0-based index in "files" with the
 * attribute "fileIndex" (integer). In the same transaction (Comments::addWithFiles): the comment is
 * created, every file is stored as an attachment of the comment (context "comment", in order,
 * uploaded by the developer of the token, no anonymization confirmation), then each reference is
 * rewritten as {"attachmentId": <id>} ("fileIndex" removed, other attributes kept) and the final
 * content is checked by the same validator as the interface. Unreferenced files stay listed with
 * the comment, as before.
 *
 * As in the interface, an image alone is not an empty comment.
 * Refusals (nothing stored: no comment, no attachment row, no file): an index out of range or not a
 * non-negative integer, invalid base64, a reference to an existing attachment id.
 */
final class CommentFilesTest extends WebTestCase
{
    use McpToolCallTrait;
    use TestStorageDirectoryTrait;

    private const string TOOL = 'add_comment';
    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\x00\x01\x00\x00\x05\x00\x01\r\n-\xb4\x00\x00\x00\x00IEND\xaeB`\x82";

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

    public function testContentReferencesItsFilesByIndex(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistTask($alice);
        $content = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Here is the bug:']]],
            ['type' => 'image', 'attrs' => ['fileIndex' => 0, 'alt' => 'Broken layout']],
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'Logs: '],
                ['type' => 'attachment', 'attrs' => ['fileIndex' => 1]],
            ]],
        ]];
        $files = [
            ['name' => 'screen.png', 'data' => base64_encode(self::PNG)],
            ['name' => 'logs.txt', 'data' => base64_encode("some logs\n")],
        ];

        $comment = $this->callToolSuccessfully($this->tokenOf($alice), self::TOOL, ['id' => $taskId, 'content' => $content, 'files' => $files]);

        $attachments = $this->attachmentsOf($comment['id']);
        self::assertCount(2, $attachments);
        [$screen, $logs] = $attachments;
        self::assertSame(['comment', 'comment'], [$screen->getContext()->value, $logs->getContext()->value]);
        self::assertSame(['screen.png', 'logs.txt'], [$screen->getOriginalName(), $logs->getOriginalName()]);
        self::assertSame($alice->getId(), $screen->getUploadedBy()->getId());
        self::assertSame(self::PNG, $this->storage()->read($screen));
        self::assertSame("some logs\n", $this->storage()->read($logs));

        $expected = $content;
        $expected['content'][1]['attrs'] = ['alt' => 'Broken layout', 'attachmentId' => $screen->getId()];
        $expected['content'][2]['content'][1]['attrs'] = ['attachmentId' => $logs->getId()];
        $this->assertSameDocument($expected, $this->storedComment($comment['id'])->getContent());
        $this->assertSameDocument($expected, $comment['content']);
        self::assertSame([$screen->getId(), $logs->getId()], array_map(static fn (array $a): int => $a['id'], $comment['attachments']));
    }

    public function testAnImageAloneIsAValidComment(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistTask($alice);

        $comment = $this->callToolSuccessfully($this->tokenOf($alice), self::TOOL, [
            'id' => $taskId,
            'content' => ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['fileIndex' => 0]]]],
            'files' => [['name' => 'screen.png', 'data' => base64_encode(self::PNG)]],
        ]);

        $attachments = $this->attachmentsOf($comment['id']);
        self::assertCount(1, $attachments);
        self::assertSame($attachments[0]->getId(), $this->storedComment($comment['id'])->getContent()['content'][0]['attrs']['attachmentId']);
    }

    public function testUnreferencedFilesStayListedWithTheComment(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistTask($alice);
        $content = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Second file only']]],
            ['type' => 'image', 'attrs' => ['fileIndex' => 1]],
        ]];

        $comment = $this->callToolSuccessfully($this->tokenOf($alice), self::TOOL, ['id' => $taskId, 'content' => $content, 'files' => [
            ['name' => 'unreferenced.txt', 'data' => base64_encode('kept')],
            ['name' => 'screen.png', 'data' => base64_encode(self::PNG)],
        ]]);

        $attachments = $this->attachmentsOf($comment['id']);
        self::assertSame(['unreferenced.txt', 'screen.png'], array_map(static fn (Attachment $a): string => $a->getOriginalName(), $attachments));
        self::assertSame($attachments[1]->getId(), $this->storedComment($comment['id'])->getContent()['content'][1]['attrs']['attachmentId']);
    }

    public function testTheReferencedImageIsReadableThroughGetTaskAndGetAttachment(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $taskId = $this->persistTask($alice);

        $this->callToolSuccessfully($this->tokenOf($alice), self::TOOL, [
            'id' => $taskId,
            'content' => ['type' => 'doc', 'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Look']]],
                ['type' => 'image', 'attrs' => ['fileIndex' => 0]],
            ]],
            'files' => [['name' => 'screen.png', 'data' => base64_encode(self::PNG)]],
        ]);

        $detail = $this->callToolSuccessfully($this->tokenOf($bob), 'get_task', ['id' => $taskId]);
        $attachmentId = $detail['comments'][0]['content']['content'][1]['attrs']['attachmentId'];
        self::assertSame($detail['comments'][0]['attachments'][0]['id'], $attachmentId);
        $file = $this->callToolSuccessfully($this->tokenOf($bob), 'get_attachment', ['id' => $attachmentId]);
        self::assertSame(base64_encode(self::PNG), $file['data']);
    }

    // ------------------------------------------------------------------ refusals

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidReferences(): iterable
    {
        $png = ['name' => 'screen.png', 'data' => base64_encode(self::PNG)];
        $withImage = static fn (mixed $attrs): array => ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'See']]],
            ['type' => 'image', 'attrs' => $attrs],
        ]];

        yield 'index out of range' => [['content' => $withImage(['fileIndex' => 1]), 'files' => [$png]]];
        yield 'index without any file' => [['content' => $withImage(['fileIndex' => 0])]];
        yield 'negative index' => [['content' => $withImage(['fileIndex' => -1]), 'files' => [$png]]];
        yield 'index not an integer' => [['content' => $withImage(['fileIndex' => 'first']), 'files' => [$png]]];
        yield 'invalid base64 of a referenced file' => [['content' => $withImage(['fileIndex' => 0]), 'files' => [['name' => 'x.png', 'data' => '%%% not base64 %%%']]]];
        yield 'reference to an unknown attachment id' => [['content' => $withImage(['attachmentId' => 2_147_483_000]), 'files' => [$png]]];
        yield 'image without reference' => [['content' => $withImage(['alt' => 'nothing']), 'files' => [$png]]];
        yield 'invalid rich text around a valid reference' => [['content' => ['type' => 'doc', 'content' => [
            ['type' => 'image', 'attrs' => ['fileIndex' => 0]],
            ['type' => 'script', 'content' => [['type' => 'text', 'text' => 'x']]],
        ]], 'files' => [$png]]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidReferences')]
    public function testInvalidReferencesAreRefusedAndNothingIsStored(array $arguments): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistTask($alice);
        $filesBefore = $this->storedFileCount();

        $message = $this->callTool($this->tokenOf($alice), self::TOOL, ['id' => $taskId] + $arguments);

        $this->assertRefused($message);
        self::assertSame([], $this->commentsOf($taskId), 'No comment may be left behind.');
        self::assertSame(0, $this->attachmentCountOf($taskId), 'No attachment row may be left behind.');
        self::assertSame($filesBefore, $this->storedFileCount(), 'No file may be left in the storage.');
    }

    public function testAnAttachmentOfAnotherCommentCannotBeReferenced(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistTask($alice);
        $first = $this->callToolSuccessfully($this->tokenOf($alice), self::TOOL, [
            'id' => $taskId,
            'content' => ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['fileIndex' => 0]]]],
            'files' => [['name' => 'screen.png', 'data' => base64_encode(self::PNG)]],
        ]);
        $foreignId = $first['attachments'][0]['id'];

        $message = $this->callTool($this->tokenOf($alice), self::TOOL, [
            'id' => $taskId,
            'content' => ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['attachmentId' => $foreignId]]]],
        ]);

        $this->assertRefused($message);
        self::assertCount(1, $this->commentsOf($taskId));
    }

    // ------------------------------------------------------------------ helpers

    private function storage(): AttachmentStorage
    {
        return static::getContainer()->get(AttachmentStorage::class);
    }

    private function persistTask(Developer $creator): int
    {
        $em = $this->entityManager();
        $team = new Team('Comment files team '.$this->suffix);
        $type = new TaskType('Comment files type '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $project = new Project('Comment files project '.$this->suffix);
        $task = new Task('Commented task', $project, $team, $type, $this->managed($creator));
        foreach ([$team, $type, $association, $project, $task] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $id = (int) $task->getId();
        $em->clear();

        return $id;
    }

    private function storedComment(int $id): Comment
    {
        $this->entityManager()->clear();
        $comment = $this->entityManager()->find(Comment::class, $id);
        self::assertNotNull($comment, 'The comment must be stored.');

        return $comment;
    }

    /**
     * @return list<Attachment>
     */
    private function attachmentsOf(int $commentId): array
    {
        return static::getContainer()->get(AttachmentRepository::class)->findByComment($this->storedComment($commentId));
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

    private function attachmentCountOf(int $taskId): int
    {
        return (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM attachment WHERE task_id = ?', [$taskId]);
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
     * Same document, attribute order aside.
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
