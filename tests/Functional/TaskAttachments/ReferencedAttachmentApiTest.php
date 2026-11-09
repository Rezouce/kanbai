<?php

namespace App\Tests\Functional\TaskAttachments;

use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Developer\DeveloperRegistration;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * TASK 114: an attachment still referenced by rich text can neither be deleted nor lose its
 * reference when replaced.
 *
 * A reference is an "image" or "attachment" node whose attrs.attachmentId is the attachment id,
 * anywhere in the description or the DoD of the attachment's task, or in the content of one of
 * the comments of that task.
 *
 * - DELETE /api/attachments/{id} of a referenced attachment -> 409
 *   {"error": string naming each referencing context, "referencedBy": list of "description" |
 *   "dod" | "comment" (distinct, in this order)}; nothing changed: row, file, rich text,
 *   approvals (no reset even for a Ready for work task in the backlog).
 * - DELETE of an attachment no longer referenced (the reference was removed from the content)
 *   -> 204 as before (TASK 029/031 rules unchanged).
 * - POST /api/attachments/{id}/replace of a referenced attachment -> 200 the new attachment;
 *   in the same transaction every reference to the old id (description, DoD, comments) is
 *   rewritten to the new id: only attrs.attachmentId changes, the other attributes and nodes
 *   are kept as they are. The description can then be saved again (PATCH -> 200, no 422
 *   "foreignAttachments"). The approval reset rule of TASK 031 applies as for any replacement.
 */
final class ReferencedAttachmentApiTest extends WebTestCase
{
    use TestStorageDirectoryTrait;

    private const string PASSWORD = 'S3cret-password!';
    /** Smallest valid PNG (1x1 transparent pixel). */
    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\x00\x01\x00\x00\x05\x00\x01\r\n-\xb4\x00\x00\x00\x00IEND\xaeB`\x82";

    private KernelBrowser $client;
    private string $suffix;
    private Developer $alice;
    private Developer $bob;
    private Developer $carol;
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->register('alice@example.com', 'Alice');
        $this->bob = $this->register('bob@example.com', 'Bob');
        $this->carol = $this->register('carol@example.com', 'Carol');
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        self::wipeStorageDirectory();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- delete

    public function testDeletingAnAttachmentReferencedByTheDescriptionIsRefused(): void
    {
        $task = $this->persistTask(approvers: [$this->bob]);
        $image = $this->storage()->storeForDescription($task, $this->bob, 'screen.png', self::PNG);
        $path = $this->storage()->path($image);
        $description = self::documentWith(self::imageNode((int) $image->getId()));
        $task->setDescription($description);
        $this->entityManager()->flush();
        $this->loginAs('carol@example.com');

        $this->client->request('DELETE', '/api/attachments/'.$image->getId());

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->responseJson();
        self::assertIsString($json['error'] ?? null);
        self::assertStringContainsStringIgnoringCase('description', $json['error']);
        self::assertSame(['description'], $json['referencedBy'] ?? null);

        self::assertSame([$image->getId()], $this->attachmentIds($task));
        self::assertFileExists($path);
        self::assertSame($description, $this->storedDescription($task));
        self::assertSame(1, $this->countApprovals($task), 'A refused deletion changes nothing: no approval reset.');

        $this->client->request('GET', '/api/attachments/'.$image->getId());
        self::assertResponseStatusCodeSame(200);
    }

    public function testDeletingAnAttachmentReferencedByTheDodIsRefused(): void
    {
        $task = $this->persistTask(approvers: [$this->bob]);
        $file = $this->storage()->storeForDod($task, $this->bob, 'checklist.txt', 'check');
        $task->setDod(self::documentWith(self::fileNode((int) $file->getId(), 'checklist.txt')));
        $this->entityManager()->flush();
        $this->loginAs('carol@example.com');

        $this->client->request('DELETE', '/api/attachments/'.$file->getId());

        self::assertResponseStatusCodeSame(409);
        $json = $this->responseJson();
        self::assertStringContainsStringIgnoringCase('dod', (string) ($json['error'] ?? ''));
        self::assertSame(['dod'], $json['referencedBy'] ?? null);
        self::assertSame([$file->getId()], $this->attachmentIds($task));
        self::assertSame(1, $this->countApprovals($task));
    }

    public function testDeletingAnAttachmentReferencedByACommentIsRefused(): void
    {
        $task = $this->persistTask(approvers: [$this->bob]);
        $attachment = $this->storage()->storeForTask($task, $this->bob, 'logs.txt', 'some logs');
        $path = $this->storage()->path($attachment);
        $content = self::documentWith(self::fileNode((int) $attachment->getId(), 'logs.txt'));
        $comment = $this->persistComment($task, $this->carol, $content);
        $this->loginAs('carol@example.com');

        $this->client->request('DELETE', '/api/attachments/'.$attachment->getId());

        self::assertResponseStatusCodeSame(409);
        $json = $this->responseJson();
        self::assertStringContainsStringIgnoringCase('comment', (string) ($json['error'] ?? ''));
        self::assertSame(['comment'], $json['referencedBy'] ?? null);
        self::assertSame([$attachment->getId()], $this->attachmentIds($task));
        self::assertFileExists($path);
        self::assertSame($content, $this->storedCommentContent($comment));
        self::assertSame(1, $this->countApprovals($task));
    }

    public function testTheErrorListsEveryReferencingContext(): void
    {
        $task = $this->persistTask();
        $image = $this->storage()->storeForDescription($task, $this->bob, 'screen.png', self::PNG);
        $id = (int) $image->getId();
        $task->setDescription(self::documentWith(self::imageNode($id)));
        $task->setDod(self::documentWith(self::imageNode($id)));
        $this->persistComment($task, $this->carol, self::documentWith(self::imageNode($id)));
        $this->loginAs('carol@example.com');

        $this->client->request('DELETE', '/api/attachments/'.$id);

        self::assertResponseStatusCodeSame(409);
        $json = $this->responseJson();
        self::assertSame(['description', 'dod', 'comment'], $json['referencedBy'] ?? null);
        $error = (string) ($json['error'] ?? '');
        self::assertStringContainsStringIgnoringCase('description', $error);
        self::assertStringContainsStringIgnoringCase('dod', $error);
        self::assertStringContainsStringIgnoringCase('comment', $error);
        self::assertSame([$id], $this->attachmentIds($task));
    }

    public function testAReferenceNestedDeepInTheDocumentCounts(): void
    {
        $task = $this->persistTask();
        $image = $this->storage()->storeForDescription($task, $this->bob, 'screen.png', self::PNG);
        $task->setDescription(['type' => 'doc', 'content' => [
            ['type' => 'bulletList', 'content' => [
                ['type' => 'listItem', 'content' => [
                    ['type' => 'blockquote', 'content' => [self::imageNode((int) $image->getId())]],
                ]],
            ]],
        ]]);
        $this->entityManager()->flush();
        $this->loginAs('carol@example.com');

        $this->client->request('DELETE', '/api/attachments/'.$image->getId());

        self::assertResponseStatusCodeSame(409);
        self::assertSame([$image->getId()], $this->attachmentIds($task));
    }

    public function testAnAttachmentNoLongerReferencedCanBeDeleted(): void
    {
        $task = $this->persistTask(approvers: [$this->bob]);
        $image = $this->storage()->storeForDescription($task, $this->bob, 'screen.png', self::PNG);
        $other = $this->storage()->storeForDescription($task, $this->bob, 'other.png', self::PNG);
        $path = $this->storage()->path($image);
        // Only the other attachment is referenced; the text mentions the id without being a reference.
        $task->setDescription(self::documentWith(
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'attachmentId '.$image->getId()]]],
            self::imageNode((int) $other->getId()),
        ));
        $this->entityManager()->flush();
        $this->loginAs('carol@example.com');

        $this->client->request('DELETE', '/api/attachments/'.$image->getId());

        self::assertResponseStatusCodeSame(204);
        self::assertSame([$other->getId()], $this->attachmentIds($task));
        self::assertFileDoesNotExist($path);
        self::assertSame(0, $this->countApprovals($task), 'TASK 031 unchanged: a successful deletion resets the approvals of a Ready task in the backlog.');
    }

    public function testAReferenceInAnotherTaskDoesNotBlockTheDeletion(): void
    {
        $task = $this->persistTask();
        $other = $this->persistTask();
        $attachment = $this->storage()->storeForTask($task, $this->bob, 'x.txt', 'x');
        // Not a valid reference (foreign attachment), but it must not be taken into account.
        $other->setDescription(self::documentWith(self::fileNode((int) $attachment->getId(), 'x.txt')));
        $this->entityManager()->flush();
        $this->loginAs('carol@example.com');

        $this->client->request('DELETE', '/api/attachments/'.$attachment->getId());

        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $this->attachmentIds($task));
    }

    // ---------------------------------------------------------------- replace

    public function testReplacingAnAttachmentReferencedByTheDescriptionRewritesTheReference(): void
    {
        $task = $this->persistTask(approvers: [$this->bob]);
        $old = $this->storage()->storeForDescription($task, $this->bob, 'v1.png', self::PNG);
        $kept = $this->storage()->storeForDescription($task, $this->bob, 'kept.png', self::PNG);
        $oldId = (int) $old->getId();
        $keptId = (int) $kept->getId();
        $oldPath = $this->storage()->path($old);
        $task->setDescription(self::documentWith(
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Before']]],
            self::imageNode($oldId, 'login error'),
            ['type' => 'blockquote', 'content' => [self::imageNode($oldId, 'again')]],
            self::imageNode($keptId),
        ));
        $this->entityManager()->flush();
        $this->loginAs('carol@example.com');

        $this->client->request('POST', '/api/attachments/'.$oldId.'/replace', ['anonymized' => '1'], ['file' => $this->upload(self::PNG, 'v2.png')]);

        self::assertResponseStatusCodeSame(200);
        $newId = $this->responseJson()['id'];
        self::assertIsInt($newId);
        self::assertNotSame($oldId, $newId);
        self::assertSame([$keptId, $newId], $this->attachmentIds($task));
        self::assertFileDoesNotExist($oldPath);

        self::assertEquals(self::documentWith(
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Before']]],
            self::imageNode($newId, 'login error'),
            ['type' => 'blockquote', 'content' => [self::imageNode($newId, 'again')]],
            self::imageNode($keptId),
        ), $this->storedDescription($task));
        self::assertSame(0, $this->countApprovals($task), 'TASK 031 unchanged: a successful replacement resets the approvals.');

        // The description shown by the API references the new attachment and can be saved again.
        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);
        $description = $this->responseJson()['description'];
        self::assertSame($newId, $description['content'][1]['attrs']['attachmentId']);

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['description' => $description]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($newId, $this->storedDescription($task)['content'][1]['attrs']['attachmentId']);
    }

    public function testReplacingRewritesTheReferencesOfTheDodAndOfTheComments(): void
    {
        $task = $this->persistTask();
        $old = $this->storage()->storeForDod($task, $this->bob, 'v1.txt', 'version 1');
        $oldId = (int) $old->getId();
        $task->setDod(self::documentWith(self::fileNode($oldId, 'v1.txt')));
        $comment = $this->persistComment($task, $this->carol, self::documentWith(self::fileNode($oldId, 'v1.txt')));
        $untouched = $this->persistComment($task, $this->carol, self::documentWith(['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello']]]));
        $this->loginAs('carol@example.com');

        $this->client->request('POST', '/api/attachments/'.$oldId.'/replace', ['anonymized' => '1'], ['file' => $this->upload('version 2', 'v2.txt')]);

        self::assertResponseStatusCodeSame(200);
        $newId = $this->responseJson()['id'];
        self::assertIsInt($newId);
        self::assertEquals(self::documentWith(self::fileNode($newId, 'v1.txt')), $this->storedDod($task));
        self::assertEquals(self::documentWith(self::fileNode($newId, 'v1.txt')), $this->storedCommentContent($comment));
        self::assertSame(self::documentWith(['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello']]]), $this->storedCommentContent($untouched));

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['dod' => $this->storedDod($task)]);
        self::assertResponseStatusCodeSame(200);
    }

    public function testARefusedReplacementOfAReferencedAttachmentChangesNothing(): void
    {
        $task = $this->persistTask(approvers: [$this->bob]);
        $old = $this->storage()->storeForDescription($task, $this->bob, 'v1.png', self::PNG);
        $description = self::documentWith(self::imageNode((int) $old->getId()));
        $task->setDescription($description);
        $this->entityManager()->flush();
        $this->loginAs('carol@example.com');

        // No anonymization confirmation: 422.
        $this->client->request('POST', '/api/attachments/'.$old->getId().'/replace', [], ['file' => $this->upload(self::PNG, 'v2.png')]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([$old->getId()], $this->attachmentIds($task));
        self::assertSame($description, $this->storedDescription($task));
        self::assertSame(1, $this->countApprovals($task));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array<string, mixed>
     */
    private static function imageNode(int $attachmentId, ?string $alt = null): array
    {
        return ['type' => 'image', 'attrs' => ['attachmentId' => $attachmentId, 'alt' => $alt, 'title' => null]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function fileNode(int $attachmentId, string $name): array
    {
        return ['type' => 'attachment', 'attrs' => ['attachmentId' => $attachmentId, 'name' => $name]];
    }

    /**
     * @param array<string, mixed> ...$nodes
     *
     * @return array<string, mixed>
     */
    private static function documentWith(array ...$nodes): array
    {
        return ['type' => 'doc', 'content' => array_values($nodes)];
    }

    private function upload(string $content, string $originalName): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'kanbai-114-upload-');
        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, $originalName, null, null, true);
    }

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, self::PASSWORD);
    }

    private function loginAs(string $email): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->jsonRequest('POST', '/api/login', ['email' => $email, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * A task created by Alice in the backlog, whose type requires one approval (Ready for work
     * as soon as it has one approver). Fixtures must be created before the first request.
     *
     * @param list<Developer> $approvers
     */
    private function persistTask(array $approvers = []): Task
    {
        $entityManager = $this->entityManager();
        $unique = $this->suffix.' '.bin2hex(random_bytes(3));
        $project = new Project('Task 114 project '.$unique);
        $team = new Team('Task 114 team '.$unique);
        $type = new TaskType('Task 114 type '.$unique);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(1);
        $task = new Task('Fix the login page', $project, $team, $type, $this->alice);
        foreach ([$project, $team, $type, $association, $task] as $entity) {
            $entityManager->persist($entity);
        }
        foreach ($approvers as $approver) {
            $task->approve($approver);
        }
        $entityManager->flush();

        return $task;
    }

    /**
     * Persisted directly (no validation): references to any attachment of the task are possible.
     *
     * @param array<string, mixed> $content
     */
    private function persistComment(Task $task, Developer $author, array $content): Comment
    {
        $comment = new Comment($task, $author, $content);
        $this->entityManager()->persist($comment);
        $this->entityManager()->flush();

        return $comment;
    }

    private function storage(): AttachmentStorage
    {
        return static::getContainer()->get(AttachmentStorage::class);
    }

    /**
     * @return list<int>
     */
    private function attachmentIds(Task $task): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM attachment WHERE task_id = ? ORDER BY id', [$task->getId()]));
    }

    private function countApprovals(Task $task): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM approval WHERE task_id = ?', [$task->getId()]);
    }

    /**
     * @return array<mixed>|null
     */
    private function storedDescription(Task $task): ?array
    {
        return $this->decode($this->connection()->fetchOne('SELECT description FROM task WHERE id = ?', [$task->getId()]));
    }

    /**
     * @return array<mixed>|null
     */
    private function storedDod(Task $task): ?array
    {
        return $this->decode($this->connection()->fetchOne('SELECT dod FROM task WHERE id = ?', [$task->getId()]));
    }

    /**
     * @return array<mixed>|null
     */
    private function storedCommentContent(Comment $comment): ?array
    {
        return $this->decode($this->connection()->fetchOne('SELECT content FROM comment WHERE id = ?', [$comment->getId()]));
    }

    /**
     * @return array<mixed>|null
     */
    private function decode(mixed $json): ?array
    {
        if (null === $json) {
            return null;
        }
        self::assertIsString($json);
        $decoded = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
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
