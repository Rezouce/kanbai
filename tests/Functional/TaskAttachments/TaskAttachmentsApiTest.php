<?php

namespace App\Tests\Functional\TaskAttachments;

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
use App\Service\Attachment\AttachmentStorage;
use App\Service\Developer\DeveloperRegistration;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * TASK 029: attachments of a task through the API.
 *
 * Attachment JSON:
 *   {"id": int, "originalName": string, "mimeType": string (detected from the content),
 *    "size": int (bytes), "context": "task"|"description"|"dod"|"comment",
 *    "uploadedBy": {"id", "name", "avatar"}, "createdAt": string (ISO 8601, UTC),
 *    "url": "/api/attachments/{id}"}
 *
 * - POST /api/tasks/{id}/attachments (multipart): "file" (any format), "anonymized" (the UI
 *   confirmation, must be "1" or "true"), optional "context" = task (default) | description |
 *   dod -> 201 the attachment JSON. 422 {"error"} and nothing stored when "anonymized" is
 *   missing or anything else, when "file" is missing, or when "context" is "comment" (comment
 *   attachments go through comments, TASK 030) or unknown. Adding never resets approvals.
 * - GET /api/tasks/{id}/attachments -> 200 list of the task's attachments of contexts
 *   task/description/dod (not comment ones), in creation order.
 * - GET /api/attachments/{id} -> 200 the stored bytes (identical to the uploaded ones: no
 *   automatic anonymization), "Content-Disposition: attachment" with a sanitized filename
 *   (images may be served inline), "X-Content-Type-Options: nosniff". Comment attachments too.
 * - DELETE /api/attachments/{id} -> 204, row and file removed. Comment attachments: 409 {"error"}.
 * - POST /api/attachments/{id}/replace (multipart "file" + "anonymized") -> 200 the JSON of the
 *   NEW attachment (new id, same task and context, uploaded by the current developer); old row
 *   and file removed. Same 422 rules as the upload; comment attachments: 409 {"error"}.
 * - Deleting or replacing resets ALL the approvals of the task iff it is Ready for work and in
 *   the backlog (not in an active sprint); otherwise approvals are kept.
 * - TASK 087, active sprint lock: uploading (any context), deleting and replacing an attachment
 *   of a task taking part in an active sprint -> 409 {"error"}, nothing changed (rows, files,
 *   approvals), whatever the UI shows. A task back in the backlog after a closed sprint is not
 *   locked. Attachments added through a comment stay allowed in an active sprint.
 * - Unknown task / attachment: 404 {"error"}. Anonymous: 401 JSON of the firewall.
 */
final class TaskAttachmentsApiTest extends WebTestCase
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

    // ---------------------------------------------------------------- authentication

    public function testAnonymousCallsAreRejected(): void
    {
        $task = $this->persistTask(requiredApprovals: 1);
        $attachment = $this->storage()->storeForTask($task, $this->bob, 'a.txt', 'a');
        $id = $attachment->getId();
        $calls = [
            ['POST', '/api/tasks/'.$task->getId().'/attachments', ['anonymized' => '1'], ['file' => $this->upload('x', 'x.txt')]],
            ['GET', '/api/tasks/'.$task->getId().'/attachments', [], []],
            ['GET', '/api/attachments/'.$id, [], []],
            ['DELETE', '/api/attachments/'.$id, [], []],
            ['POST', '/api/attachments/'.$id.'/replace', ['anonymized' => '1'], ['file' => $this->upload('y', 'y.txt')]],
        ];

        foreach ($calls as [$method, $uri, $parameters, $files]) {
            $this->client->request($method, $uri, $parameters, $files);

            self::assertResponseStatusCodeSame(401, $method.' '.$uri);
            self::assertResponseHeaderSame('Content-Type', 'application/json');
            self::assertArrayHasKey('error', $this->responseJson());
        }

        self::assertSame([$id], $this->attachmentIds($task));
        self::assertFileExists($this->storage()->path($attachment));
    }

    // ---------------------------------------------------------------- upload

    public function testUploadsAFileAttachedToTheTask(): void
    {
        $task = $this->persistTask(requiredApprovals: 1);
        $this->loginAs('bob@example.com');
        $before = new \DateTimeImmutable('-5 seconds');

        $json = $this->uploadTo($task, $this->upload('Hello Kanbai', 'notes.txt'));

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $expectedKeys = ['id', 'originalName', 'mimeType', 'size', 'context', 'uploadedBy', 'createdAt', 'url'];
        $actualKeys = array_keys($json);
        sort($expectedKeys);
        sort($actualKeys);
        self::assertSame($expectedKeys, $actualKeys);
        self::assertIsInt($json['id']);
        self::assertSame('notes.txt', $json['originalName']);
        self::assertSame('text/plain', $json['mimeType']);
        self::assertSame(12, $json['size']);
        self::assertSame('task', $json['context']);
        self::assertSame(['id' => $this->bob->getId(), 'name' => 'Bob', 'avatar' => null], $json['uploadedBy']);
        $this->assertRecentUtcDate($json['createdAt'], $before);
        self::assertSame('/api/attachments/'.$json['id'], $json['url']);

        $row = $this->connection()->fetchAssociative('SELECT * FROM attachment WHERE id = ?', [$json['id']]);
        self::assertIsArray($row);
        self::assertSame($task->getId(), (int) $row['task_id']);
        self::assertSame('task', $row['context']);
        self::assertNull($row['comment_id']);
        self::assertSame($this->bob->getId(), (int) $row['uploaded_by_id']);
        self::assertSame('Hello Kanbai', $this->storage()->read($this->findAttachment($json['id'])));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function acceptedAnonymizedValues(): iterable
    {
        yield '1' => ['1'];
        yield 'true' => ['true'];
    }

    #[DataProvider('acceptedAnonymizedValues')]
    public function testTheAnonymizationConfirmationIsAccepted(string $value): void
    {
        $task = $this->persistTask(requiredApprovals: 1);
        $this->loginAs('bob@example.com');

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/attachments', ['anonymized' => $value], ['file' => $this->upload('x', 'x.txt')]);

        self::assertResponseStatusCodeSame(201);
        self::assertCount(1, $this->attachmentIds($task));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function refusedAnonymizedValues(): iterable
    {
        yield 'missing' => [[]];
        yield 'empty' => [['anonymized' => '']];
        yield '0' => [['anonymized' => '0']];
        yield 'false' => [['anonymized' => 'false']];
        yield 'yes' => [['anonymized' => 'yes']];
    }

    /**
     * @param array<string, string> $parameters
     */
    #[DataProvider('refusedAnonymizedValues')]
    public function testUploadIsRefusedWithoutTheAnonymizationConfirmation(array $parameters): void
    {
        $task = $this->persistTask(requiredApprovals: 1);
        $this->loginAs('bob@example.com');

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/attachments', $parameters, ['file' => $this->upload('secret', 'secret.txt')]);

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([], $this->attachmentIds($task));
        self::assertSame([], $this->storedFiles());
    }

    public function testUploadWithoutAFileIsRefused(): void
    {
        $task = $this->persistTask(requiredApprovals: 1);
        $this->loginAs('bob@example.com');

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/attachments', ['anonymized' => '1']);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([], $this->attachmentIds($task));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function directContexts(): iterable
    {
        yield 'task' => ['task'];
        yield 'description' => ['description'];
        yield 'dod' => ['dod'];
    }

    #[DataProvider('directContexts')]
    public function testTheContextCanBeChosen(string $context): void
    {
        $task = $this->persistTask(requiredApprovals: 1);
        $this->loginAs('bob@example.com');

        $json = $this->uploadTo($task, $this->upload('x', 'x.txt'), $context);

        self::assertResponseStatusCodeSame(201);
        self::assertSame($context, $json['context']);
        self::assertSame($context, $this->connection()->fetchOne('SELECT context FROM attachment WHERE id = ?', [$json['id']]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedContexts(): iterable
    {
        yield 'comment' => ['comment'];
        yield 'unknown' => ['avatar'];
    }

    #[DataProvider('refusedContexts')]
    public function testCommentOrUnknownContextIsRefused(string $context): void
    {
        $task = $this->persistTask(requiredApprovals: 1);
        $this->loginAs('bob@example.com');

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/attachments', ['anonymized' => '1', 'context' => $context], ['file' => $this->upload('x', 'x.txt')]);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([], $this->attachmentIds($task));
        self::assertSame([], $this->storedFiles());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function anyFormat(): iterable
    {
        yield 'image' => ['screen.png', self::PNG];
        yield 'executable' => ['setup.exe', "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xff\xff"];
        yield 'unknown extension' => ['data.xyz', "\x00\x01\x02\xfe\xff binary"];
        yield 'html' => ['page.html', '<html><script>alert(1)</script></html>'];
    }

    #[DataProvider('anyFormat')]
    public function testAnyFormatIsAcceptedAndStoredUnchanged(string $name, string $content): void
    {
        $task = $this->persistTask(requiredApprovals: 1);
        $this->loginAs('bob@example.com');

        $json = $this->uploadTo($task, $this->upload($content, $name));

        self::assertResponseStatusCodeSame(201);
        self::assertSame($name, $json['originalName']);
        self::assertSame(\strlen($content), $json['size']);

        $this->client->request('GET', $json['url']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($content, $this->client->getInternalResponse()->getContent());
    }

    public function testUploadingKeepsTheApprovalsOfAReadyTaskInTheBacklog(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob]);
        $this->loginAs('carol@example.com');

        $this->uploadTo($task, $this->upload('x', 'x.txt'));
        self::assertResponseStatusCodeSame(201);
        $this->uploadTo($task, $this->upload('y', 'y.txt'), 'description');
        self::assertResponseStatusCodeSame(201);

        self::assertSame(1, $this->countApprovals($task));
    }

    public function testUploadingToAnUnknownTaskReturns404(): void
    {
        $this->loginAs('bob@example.com');

        $this->client->request('POST', '/api/tasks/999999999/attachments', ['anonymized' => '1'], ['file' => $this->upload('x', 'x.txt')]);

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([], $this->storedFiles());
    }

    // ---------------------------------------------------------------- list

    public function testListsTheDirectAttachmentsOfTheTaskInCreationOrder(): void
    {
        $task = $this->persistTask(requiredApprovals: 1);
        $other = $this->persistTask(requiredApprovals: 1);
        $comment = $this->persistComment($task, $this->carol);
        $first = $this->storage()->storeForTask($task, $this->bob, 'first.txt', 'first');
        $this->storage()->storeForComment($comment, $this->carol, 'comment.txt', 'comment');
        $second = $this->storage()->storeForDescription($task, $this->carol, 'second.png', self::PNG);
        $this->storage()->storeForTask($other, $this->bob, 'other.txt', 'other');
        $third = $this->storage()->storeForDod($task, $this->bob, 'third.txt', 'third');
        $this->loginAs('alice@example.com');

        $this->client->request('GET', '/api/tasks/'.$task->getId().'/attachments');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->responseJson();
        self::assertSame([$first->getId(), $second->getId(), $third->getId()], array_column($json, 'id'));
        self::assertSame(['task', 'description', 'dod'], array_column($json, 'context'));
        self::assertSame([
            'id' => $second->getId(),
            'originalName' => 'second.png',
            'mimeType' => 'image/png',
            'size' => \strlen(self::PNG),
            'context' => 'description',
            'uploadedBy' => ['id' => $this->carol->getId(), 'name' => 'Carol', 'avatar' => null],
            'createdAt' => $json[1]['createdAt'],
            'url' => '/api/attachments/'.$second->getId(),
        ], $json[1]);
    }

    public function testListOfATaskWithoutAttachmentsIsEmpty(): void
    {
        $task = $this->persistTask(requiredApprovals: 1);
        $this->loginAs('alice@example.com');

        $this->client->request('GET', '/api/tasks/'.$task->getId().'/attachments');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->responseJson());
    }

    public function testListOfAnUnknownTaskReturns404(): void
    {
        $this->loginAs('alice@example.com');

        $this->client->request('GET', '/api/tasks/999999999/attachments');

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $this->responseJson());
    }

    // ---------------------------------------------------------------- download

    public function testDownloadsTheFileAsAnAttachment(): void
    {
        $task = $this->persistTask(requiredApprovals: 1);
        $attachment = $this->storage()->storeForTask($task, $this->bob, 'notes.txt', "Some notes\n");
        $this->loginAs('alice@example.com');

        $this->client->request('GET', '/api/attachments/'.$attachment->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertSame("Some notes\n", $this->client->getInternalResponse()->getContent());
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        $disposition = (string) $this->client->getResponse()->headers->get('Content-Disposition');
        self::assertMatchesRegularExpression('/^attachment;\s*filename="?notes\.txt"?/', $disposition);
    }

    public function testTheDownloadFilenameIsSanitized(): void
    {
        $task = $this->persistTask(requiredApprovals: 1);
        $attachment = $this->storage()->storeForTask($task, $this->bob, "../../etc/pass\"wd\r\nX-Evil: 1.txt", 'evil');
        $this->loginAs('alice@example.com');

        $this->client->request('GET', '/api/attachments/'.$attachment->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertSame('evil', $this->client->getInternalResponse()->getContent());
        $disposition = (string) $this->client->getResponse()->headers->get('Content-Disposition');
        self::assertStringStartsWith('attachment', $disposition);
        self::assertStringContainsString('filename', $disposition);
        self::assertStringNotContainsString('/', $disposition);
        self::assertDoesNotMatchRegularExpression('/[\r\n]/', $disposition);
    }

    public function testCommentAttachmentsCanBeDownloaded(): void
    {
        $task = $this->persistTask(requiredApprovals: 1);
        $comment = $this->persistComment($task, $this->carol);
        $attachment = $this->storage()->storeForComment($comment, $this->carol, 'logs.txt', 'some logs');
        $this->loginAs('alice@example.com');

        $this->client->request('GET', '/api/attachments/'.$attachment->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertSame('some logs', $this->client->getInternalResponse()->getContent());
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
    }

    public function testDownloadingAnUnknownAttachmentReturns404(): void
    {
        $this->loginAs('alice@example.com');

        $this->client->request('GET', '/api/attachments/999999999');

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $this->responseJson());
    }

    // ---------------------------------------------------------------- delete

    public function testDeletesTheAttachmentAndItsFile(): void
    {
        $task = $this->persistTask(requiredApprovals: 1);
        $deleted = $this->storage()->storeForDescription($task, $this->bob, 'gone.txt', 'gone');
        $kept = $this->storage()->storeForTask($task, $this->bob, 'kept.txt', 'kept');
        $deletedPath = $this->storage()->path($deleted);
        $keptPath = $this->storage()->path($kept);
        $this->loginAs('carol@example.com');

        $this->client->request('DELETE', '/api/attachments/'.$deleted->getId());

        self::assertResponseStatusCodeSame(204);
        self::assertSame([$kept->getId()], $this->attachmentIds($task));
        self::assertFileDoesNotExist($deletedPath);
        self::assertFileExists($keptPath);

        $this->client->request('GET', '/api/attachments/'.$deleted->getId());
        self::assertResponseStatusCodeSame(404);
    }

    public function testDeletingACommentAttachmentIsRefused(): void
    {
        $task = $this->persistTask(requiredApprovals: 1);
        $comment = $this->persistComment($task, $this->carol);
        $attachment = $this->storage()->storeForComment($comment, $this->carol, 'logs.txt', 'some logs');
        $path = $this->storage()->path($attachment);
        $this->loginAs('carol@example.com');

        $this->client->request('DELETE', '/api/attachments/'.$attachment->getId());

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([$attachment->getId()], $this->attachmentIds($task));
        self::assertFileExists($path);
    }

    public function testDeletingAnUnknownAttachmentReturns404(): void
    {
        $this->loginAs('alice@example.com');

        $this->client->request('DELETE', '/api/attachments/999999999');

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $this->responseJson());
    }

    public function testDeletingResetsTheApprovalsOfAReadyTaskInTheBacklog(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob, $this->carol]);
        $attachment = $this->storage()->storeForTask($task, $this->bob, 'x.txt', 'x');
        $this->loginAs('bob@example.com');

        $this->client->request('DELETE', '/api/attachments/'.$attachment->getId());

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->countApprovals($task));
    }

    public function testDeletingKeepsTheApprovalsOfATaskThatIsNotReady(): void
    {
        $task = $this->persistTask(requiredApprovals: 2, approvers: [$this->bob]);
        $attachment = $this->storage()->storeForTask($task, $this->bob, 'x.txt', 'x');
        $this->loginAs('bob@example.com');

        $this->client->request('DELETE', '/api/attachments/'.$attachment->getId());

        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, $this->countApprovals($task));
    }

    public function testDeletingIsRefusedForATaskInAnActiveSprint(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob], inActiveSprint: true);
        $attachment = $this->storage()->storeForTask($task, $this->bob, 'x.txt', 'x');
        $path = $this->storage()->path($attachment);
        $this->loginAs('bob@example.com');

        $this->client->request('DELETE', '/api/attachments/'.$attachment->getId());

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([$attachment->getId()], $this->attachmentIds($task));
        self::assertFileExists($path);
        self::assertSame(1, $this->countApprovals($task));
    }

    // ---------------------------------------------------------------- replace

    public function testReplacesTheAttachment(): void
    {
        $task = $this->persistTask(requiredApprovals: 1);
        $old = $this->storage()->storeForDod($task, $this->bob, 'v1.txt', 'version 1');
        $oldPath = $this->storage()->path($old);
        $this->loginAs('carol@example.com');

        $this->client->request('POST', '/api/attachments/'.$old->getId().'/replace', ['anonymized' => '1'], ['file' => $this->upload('version 2!', 'v2.txt')]);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->responseJson();
        self::assertIsInt($json['id']);
        self::assertNotSame($old->getId(), $json['id']);
        self::assertSame('v2.txt', $json['originalName']);
        self::assertSame(10, $json['size']);
        self::assertSame('dod', $json['context']);
        self::assertSame(['id' => $this->carol->getId(), 'name' => 'Carol', 'avatar' => null], $json['uploadedBy']);
        self::assertSame('/api/attachments/'.$json['id'], $json['url']);

        self::assertSame([$json['id']], $this->attachmentIds($task));
        self::assertFileDoesNotExist($oldPath);

        $this->client->request('GET', $json['url']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('version 2!', $this->client->getInternalResponse()->getContent());
        $this->client->request('GET', '/api/attachments/'.$old->getId());
        self::assertResponseStatusCodeSame(404);
    }

    #[DataProvider('refusedAnonymizedValues')]
    public function testReplacingIsRefusedWithoutTheAnonymizationConfirmation(array $parameters): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob]);
        $old = $this->storage()->storeForTask($task, $this->bob, 'v1.txt', 'version 1');
        $this->loginAs('carol@example.com');

        $this->client->request('POST', '/api/attachments/'.$old->getId().'/replace', $parameters, ['file' => $this->upload('version 2', 'v2.txt')]);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([$old->getId()], $this->attachmentIds($task));
        self::assertSame('version 1', $this->storage()->read($this->findAttachment($old->getId())));
        self::assertCount(1, $this->storedFiles());
        self::assertSame(1, $this->countApprovals($task));
    }

    public function testReplacingACommentAttachmentIsRefused(): void
    {
        $task = $this->persistTask(requiredApprovals: 1);
        $comment = $this->persistComment($task, $this->carol);
        $attachment = $this->storage()->storeForComment($comment, $this->carol, 'logs.txt', 'some logs');
        $this->loginAs('carol@example.com');

        $this->client->request('POST', '/api/attachments/'.$attachment->getId().'/replace', ['anonymized' => '1'], ['file' => $this->upload('other', 'other.txt')]);

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([$attachment->getId()], $this->attachmentIds($task));
        self::assertSame('some logs', $this->storage()->read($this->findAttachment($attachment->getId())));
    }

    public function testReplacingAnUnknownAttachmentReturns404(): void
    {
        $this->loginAs('alice@example.com');

        $this->client->request('POST', '/api/attachments/999999999/replace', ['anonymized' => '1'], ['file' => $this->upload('x', 'x.txt')]);

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([], $this->storedFiles());
    }

    public function testReplacingResetsTheApprovalsOfAReadyTaskInTheBacklog(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob]);
        $old = $this->storage()->storeForTask($task, $this->bob, 'v1.txt', 'v1');
        $this->loginAs('carol@example.com');

        $this->client->request('POST', '/api/attachments/'.$old->getId().'/replace', ['anonymized' => '1'], ['file' => $this->upload('v2', 'v2.txt')]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(0, $this->countApprovals($task));
    }

    public function testReplacingIsRefusedForATaskInAnActiveSprint(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob], inActiveSprint: true);
        $old = $this->storage()->storeForTask($task, $this->bob, 'v1.txt', 'v1');
        $path = $this->storage()->path($old);
        $this->loginAs('carol@example.com');

        $this->client->request('POST', '/api/attachments/'.$old->getId().'/replace', ['anonymized' => '1'], ['file' => $this->upload('v2', 'v2.txt')]);

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([$old->getId()], $this->attachmentIds($task));
        self::assertSame('v1', $this->storage()->read($this->findAttachment($old->getId())));
        self::assertFileExists($path);
        self::assertCount(1, $this->storedFiles());
        self::assertSame(1, $this->countApprovals($task));
    }

    // ---------------------------------------------------------------- active sprint lock (TASK 087)

    #[DataProvider('directContexts')]
    public function testUploadingIsRefusedForATaskInAnActiveSprint(string $context): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob], inActiveSprint: true);
        $this->loginAs('bob@example.com');

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/attachments', ['anonymized' => '1', 'context' => $context], ['file' => $this->upload('x', 'x.txt')]);

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([], $this->attachmentIds($task));
        self::assertSame([], $this->storedFiles());
        self::assertSame(1, $this->countApprovals($task));
    }

    public function testTheLockAppliesToADoneTaskOfTheActiveSprint(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, inActiveSprint: true, status: TaskStatus::Done);
        $attachment = $this->storage()->storeForTask($task, $this->bob, 'x.txt', 'x');
        $this->loginAs('bob@example.com');

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/attachments', ['anonymized' => '1'], ['file' => $this->upload('y', 'y.txt')]);
        self::assertResponseStatusCodeSame(409);
        $this->client->request('POST', '/api/attachments/'.$attachment->getId().'/replace', ['anonymized' => '1'], ['file' => $this->upload('z', 'z.txt')]);
        self::assertResponseStatusCodeSame(409);
        $this->client->request('DELETE', '/api/attachments/'.$attachment->getId());
        self::assertResponseStatusCodeSame(409);

        self::assertSame([$attachment->getId()], $this->attachmentIds($task));
    }

    public function testATaskBackInTheBacklogAfterAClosedSprintIsNotLocked(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob], inActiveSprint: true, closeSprint: true);
        $old = $this->storage()->storeForTask($task, $this->bob, 'v1.txt', 'v1');
        $this->loginAs('carol@example.com');

        $added = $this->uploadTo($task, $this->upload('x', 'x.txt'));
        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $this->countApprovals($task), 'Adding never resets the approvals.');

        $this->client->request('POST', '/api/attachments/'.$old->getId().'/replace', ['anonymized' => '1'], ['file' => $this->upload('v2', 'v2.txt')]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(0, $this->countApprovals($task), 'Ready for work in the backlog: replacing resets the approvals.');

        $this->client->request('DELETE', '/api/attachments/'.$added['id']);
        self::assertResponseStatusCodeSame(204);
    }

    public function testCommentAttachmentsStayAllowedInAnActiveSprint(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob], inActiveSprint: true);
        $comment = $this->persistComment($task, $this->carol);
        $this->loginAs('carol@example.com');

        $this->client->request('POST', '/api/comments/'.$comment->getId().'/attachments', ['anonymized' => '1'], ['file' => $this->upload('some logs', 'logs.txt')]);

        self::assertResponseStatusCodeSame(201);
        $json = $this->responseJson();
        self::assertSame('comment', $json['context']);
        self::assertSame([$json['id']], $this->attachmentIds($task));
        self::assertSame(1, $this->countApprovals($task));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array<mixed>
     */
    private function uploadTo(Task $task, UploadedFile $file, ?string $context = null): array
    {
        $parameters = ['anonymized' => '1'];
        if (null !== $context) {
            $parameters['context'] = $context;
        }
        $this->client->request('POST', '/api/tasks/'.$task->getId().'/attachments', $parameters, ['file' => $file]);

        return $this->responseJson();
    }

    private function upload(string $content, string $originalName): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'kanbai-029-upload-');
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
     * A task created by Alice, whose type is associated with its own team with the given rule.
     * Fixtures must be created before the first request (the kernel is rebooted between requests).
     *
     * @param list<Developer> $approvers
     */
    private function persistTask(int $requiredApprovals, array $approvers = [], bool $inActiveSprint = false, bool $closeSprint = false, ?TaskStatus $status = null): Task
    {
        $entityManager = $this->entityManager();
        $unique = $this->suffix.' '.bin2hex(random_bytes(3));
        $project = new Project('Task 029 project '.$unique);
        $team = new Team('Task 029 team '.$unique);
        $type = new TaskType('Task 029 type '.$unique);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $task = new Task('Fix the login page', $project, $team, $type, $this->alice);
        foreach ([$project, $team, $type, $association, $task] as $entity) {
            $entityManager->persist($entity);
        }
        foreach ($approvers as $approver) {
            $task->approve($approver);
        }
        if ($inActiveSprint) {
            $sprint = new Sprint($team, 1, 'Sprint 1 - '.$unique);
            $entityManager->persist($sprint);
            $entityManager->persist(SprintOccurrence::planned($sprint, $task, null));
            if ($closeSprint) {
                $sprint->close();
            }
        }
        if (null !== $status) {
            $task->moveToStatus($status);
        }
        $entityManager->flush();

        return $task;
    }

    private function persistComment(Task $task, Developer $author): Comment
    {
        $comment = new Comment($task, $author, ['type' => 'doc', 'content' => []]);
        $this->entityManager()->persist($comment);
        $this->entityManager()->flush();

        return $comment;
    }

    private function storage(): AttachmentStorage
    {
        return static::getContainer()->get(AttachmentStorage::class);
    }

    private function findAttachment(int $id): Attachment
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();
        $attachment = $entityManager->find(Attachment::class, $id);
        self::assertNotNull($attachment);

        return $attachment;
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
     * @return list<string> the files currently in the storage directory
     */
    private function storedFiles(): array
    {
        $directory = self::storageDirectory();
        if (!is_dir($directory)) {
            return [];
        }

        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    private function assertRecentUtcDate(mixed $value, \DateTimeImmutable $before): void
    {
        self::assertIsString($value);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|\+00:00)$/', $value);
        $date = new \DateTimeImmutable($value);
        self::assertGreaterThanOrEqual($before, $date);
        self::assertLessThanOrEqual(new \DateTimeImmutable('+5 seconds'), $date);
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
