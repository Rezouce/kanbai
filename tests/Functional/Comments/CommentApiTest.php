<?php

namespace App\Tests\Functional\Comments;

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
use App\Tests\Functional\VersionedAvatarUrlTrait;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * TASK 030: comments through the API (logic in App\Service\Comment\Comments).
 *
 * Comment JSON:
 *   {"id": int, "author": {"id", "name", "avatar"}, "content": TipTap document (array),
 *    "attachments": [attachment JSON of TASK 029, in creation order],
 *    "createdAt": string (ISO 8601, UTC), "updatedAt": string (ISO 8601, UTC)}
 * Attachment JSON (TASK 029):
 *   {"id", "originalName", "mimeType", "size", "context": "comment",
 *    "uploadedBy": {"id", "name", "avatar"}, "createdAt", "url": "/api/attachments/{id}"}
 *
 * - GET /api/tasks/{id}/comments -> 200 list of comment JSON ordered by createdAt then id
 *   (archived tasks too; authors shown even when deactivated).
 * - POST /api/tasks/{id}/comments JSON {"content"} -> 201 comment JSON. Any authenticated
 *   developer, also on a blocked task or a task in an active sprint. 422 (nothing created) when
 *   content is missing / not a document, empty (no non-whitespace text nor image/attachment
 *   node), refused by the rich text validator (TASK 027), or references an attachment that is
 *   not one of this comment's attachments.
 * - POST /api/comments/{id}/attachments multipart "file" + "anonymized=1" -> 201 attachment
 *   JSON; author only (403); missing file or confirmation -> 422; nothing stored on refusal.
 * - PATCH /api/comments/{id} JSON {"content"} -> 200 comment JSON; author only (403); same 422
 *   rules (references to the comment's own attachments allowed); unreferenced attachments kept.
 * - DELETE /api/comments/{id} -> 204; author only (403); comment and its attachments (rows and
 *   files) deleted for good.
 * - Unknown task / comment -> 404 {"error"}; 403 -> {"error"}; anonymous -> 401 {"error"}.
 * - No comment operation changes the approvals of the task.
 */
final class CommentApiTest extends WebTestCase
{
    use TestStorageDirectoryTrait;
    use VersionedAvatarUrlTrait;

    private const string PASSWORD = 'S3cret-password!';
    /** 1x1 transparent PNG. */
    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\x00\x01\x00\x00\x05\x00\x01\r\n-\xb4\x00\x00\x00\x00IEND\xaeB`\x82";

    private KernelBrowser $client;
    private string $suffix;
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            @unlink($path);
        }
        self::wipeStorageDirectory();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- authentication / unknown ids

    public function testAnonymousCallsAreRejected(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $comment = $this->persistComment($task, $alice, self::doc('Existing'));

        $this->client->request('GET', '/api/tasks/'.$task->getId().'/comments');
        $this->assertJsonError(401);
        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/comments', ['content' => self::doc('Hello')]);
        $this->assertJsonError(401);
        $this->client->jsonRequest('PATCH', '/api/comments/'.$comment->getId(), ['content' => self::doc('Changed')]);
        $this->assertJsonError(401);
        $this->client->request('POST', '/api/comments/'.$comment->getId().'/attachments', ['anonymized' => '1'], ['file' => $this->uploadedFile('logs.txt', 'some logs')]);
        $this->assertJsonError(401);
        $this->client->request('DELETE', '/api/comments/'.$comment->getId());
        $this->assertJsonError(401);

        self::assertSame(1, $this->countComments($task));
        self::assertSame(self::doc('Existing'), $this->storedContent($comment));
        self::assertSame(0, $this->countAttachments($task));
    }

    public function testUnknownTaskOrCommentIsNotFound(): void
    {
        $this->register('alice@example.com', 'Alice');
        $this->loginAs('alice@example.com');
        $unknown = 2147483000;

        $this->client->request('GET', '/api/tasks/'.$unknown.'/comments');
        $this->assertJsonError(404);
        $this->client->jsonRequest('POST', '/api/tasks/'.$unknown.'/comments', ['content' => self::doc('Hello')]);
        $this->assertJsonError(404);
        $this->client->jsonRequest('PATCH', '/api/comments/'.$unknown, ['content' => self::doc('Changed')]);
        $this->assertJsonError(404);
        $this->client->request('POST', '/api/comments/'.$unknown.'/attachments', ['anonymized' => '1'], ['file' => $this->uploadedFile('logs.txt', 'some logs')]);
        $this->assertJsonError(404);
        $this->client->request('DELETE', '/api/comments/'.$unknown);
        $this->assertJsonError(404);
    }

    // ---------------------------------------------------------------- creation

    public function testAnyDeveloperCommentsATask(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice);
        $this->loginAs('carol@example.com');
        $before = new \DateTimeImmutable('-5 seconds');
        $content = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'Looks '],
                ['type' => 'text', 'text' => 'good', 'marks' => [['type' => 'bold']]],
            ]],
        ]];

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/comments', ['content' => $content]);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->responseJson();
        $keys = array_keys($json);
        sort($keys);
        self::assertSame(['attachments', 'author', 'content', 'createdAt', 'id', 'sprintOccurrence', 'updatedAt'], $keys);
        self::assertIsInt($json['id']);
        self::assertSame(['id' => $carol->getId(), 'name' => 'Carol', 'avatar' => null], $json['author']);
        self::assertSame($content, $json['content']);
        self::assertSame([], $json['attachments']);
        $this->assertRecentUtcDate($json['createdAt'], $before);
        self::assertSame($json['createdAt'], $json['updatedAt']);

        $row = $this->connection()->fetchAssociative('SELECT task_id, author_id, content FROM comment WHERE id = ?', [$json['id']]);
        self::assertIsArray($row);
        self::assertSame($task->getId(), (int) $row['task_id']);
        self::assertSame($carol->getId(), (int) $row['author_id']);
        self::assertSame($content, json_decode((string) $row['content'], true, flags: \JSON_THROW_ON_ERROR));

        $this->client->request('GET', '/api/tasks/'.$task->getId().'/comments');
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$json], $this->responseJson());
    }

    public function testABlockedTaskCanBeCommented(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $managed = $this->managedTask($task);
        $managed->block($this->managed($alice), 'Waiting for the API');
        $this->entityManager()->flush();
        $this->loginAs('alice@example.com');

        $this->postComment($task, self::doc('Still waiting'));

        self::assertSame(1, $this->countComments($task));
        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertTrue($this->responseJson()['blocked']);
    }

    public function testATaskInAnActiveSprintCanBeCommented(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $managed = $this->managedTask($task);
        $sprint = new Sprint($managed->getTeam(), 1, 'Sprint 1 '.$this->suffix);
        $this->entityManager()->persist($sprint);
        $this->entityManager()->persist(SprintOccurrence::planned($sprint, $managed, null));
        $this->entityManager()->flush();
        $this->loginAs('alice@example.com');

        $this->postComment($task, self::doc('Started'));

        self::assertSame(1, $this->countComments($task));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'missing content' => [[]];
        yield 'null content' => [['content' => null]];
        yield 'string content' => [['content' => 'Hello']];
        yield 'empty document' => [['content' => ['type' => 'doc', 'content' => []]]];
        yield 'empty paragraph' => [['content' => ['type' => 'doc', 'content' => [['type' => 'paragraph']]]]];
        yield 'whitespace only' => [['content' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => '   ']]]]]]];
        yield 'not a doc root' => [['content' => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello']]]]];
        yield 'unknown node' => [['content' => ['type' => 'doc', 'content' => [['type' => 'script', 'content' => [['type' => 'text', 'text' => 'alert(1)']]]]]]];
        yield 'javascript link' => [['content' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'click', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]]],
        ]]]]]];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidBodies')]
    public function testAnInvalidCommentIsRefused(array $body): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/comments', $body);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->countComments($task));
    }

    public function testANewCommentCannotReferenceAnotherCommentsAttachment(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $this->loginAs('alice@example.com');
        $other = $this->postComment($task, self::doc('With a screenshot'));
        $image = $this->uploadAttachment($other['id'], 'screen.png', self::PNG);

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/comments', ['content' => self::docWithImage('Same screenshot', $image['id'])]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, $this->countComments($task));
    }

    public function testANewCommentCannotReferenceAnAttachmentOfAnotherTask(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $otherTask = $this->persistTask($alice);
        $image = $this->storage()->storeForDescription($this->managedTask($otherTask), $this->managed($alice), 'screen.png', self::PNG);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/comments', ['content' => self::docWithImage('Other task', (int) $image->getId())]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->countComments($task));
    }

    public function testCommentingDoesNotChangeTheApprovals(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, requiredApprovals: 1);
        $this->managedTask($task)->approve($this->managed($bob));
        $this->entityManager()->flush();
        $this->loginAs('carol@example.com');
        $this->assertApprovals($task, 1, true);

        $comment = $this->postComment($task, self::doc('A remark'));
        $this->assertApprovals($task, 1, true);
        $attachment = $this->uploadAttachment($comment['id'], 'screen.png', self::PNG);
        $this->assertApprovals($task, 1, true);
        $this->patchComment($comment['id'], self::docWithImage('A remark', $attachment['id']));
        $this->assertApprovals($task, 1, true);
        $this->client->request('DELETE', '/api/comments/'.$comment['id']);
        self::assertResponseStatusCodeSame(204);
        $this->assertApprovals($task, 1, true);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM approval WHERE task_id = ? AND developer_id = ?', [$task->getId(), $bob->getId()]));
    }

    // ---------------------------------------------------------------- listing

    public function testCommentsAreListedOldestFirst(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice);
        $otherTask = $this->persistTask($alice);
        $this->loginAs('alice@example.com');
        $first = $this->postComment($task, self::doc('First'));
        $second = $this->postComment($task, self::doc('Second'));
        $this->postComment($otherTask, self::doc('Elsewhere'));
        $this->loginAs('bob@example.com');
        $third = $this->postComment($task, self::doc('Third'));

        $this->client->request('GET', '/api/tasks/'.$task->getId().'/comments');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([$first, $second, $third], $this->responseJson());
    }

    public function testCommentsAreOrderedByCreationDateNotById(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $this->loginAs('alice@example.com');
        $first = $this->postComment($task, self::doc('First'));
        $second = $this->postComment($task, self::doc('Second'));
        // The first comment is moved after the second one.
        $this->connection()->executeStatement("UPDATE comment SET created_at = created_at + INTERVAL '1 hour' WHERE id = ?", [$first['id']]);

        $this->client->request('GET', '/api/tasks/'.$task->getId().'/comments');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([$second['id'], $first['id']], array_column($this->responseJson(), 'id'));
    }

    public function testATaskWithoutCommentsHasAnEmptyList(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $this->loginAs('alice@example.com');

        $this->client->request('GET', '/api/tasks/'.$task->getId().'/comments');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->responseJson());
    }

    public function testCommentsOfAnArchivedTaskStayVisible(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $this->loginAs('alice@example.com');
        $comment = $this->postComment($task, self::doc('History'));
        $this->managedTask($task)->archive();
        $this->entityManager()->flush();

        $this->client->request('GET', '/api/tasks/'.$task->getId().'/comments');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([$comment], $this->responseJson());
    }

    public function testCommentsOfADeactivatedAuthorStayVisible(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice);
        $this->loginAs('bob@example.com');
        $comment = $this->postComment($task, self::doc('Before leaving'));
        $managedBob = $this->managed($bob);
        $managedBob->setAvatar(str_repeat('ab', 16));
        $managedBob->deactivate();
        $this->entityManager()->flush();
        $this->loginAs('alice@example.com');

        $this->client->request('GET', '/api/tasks/'.$task->getId().'/comments');

        self::assertResponseStatusCodeSame(200);
        $json = $this->responseJson();
        self::assertCount(1, $json);
        self::assertSame($comment['id'], $json[0]['id']);
        self::assertSame(['id' => $bob->getId(), 'name' => 'Bob', 'avatar' => self::assertVersionedAvatarUrl($bob->getId(), $json[0]['author']['avatar'] ?? null)], $json[0]['author']);
        self::assertSame(self::doc('Before leaving'), $json[0]['content']);
    }

    // ---------------------------------------------------------------- attachments

    public function testTheAuthorAddsAttachmentsToTheirComment(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice);
        $this->loginAs('carol@example.com');
        $comment = $this->postComment($task, self::doc('See attached'));
        $before = new \DateTimeImmutable('-5 seconds');

        $this->client->request('POST', '/api/comments/'.$comment['id'].'/attachments', ['anonymized' => '1'], ['file' => $this->uploadedFile('screen.png', self::PNG)]);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $image = $this->responseJson();
        $keys = array_keys($image);
        sort($keys);
        self::assertSame(['context', 'createdAt', 'id', 'mimeType', 'originalName', 'size', 'uploadedBy', 'url'], $keys);
        self::assertIsInt($image['id']);
        self::assertSame('screen.png', $image['originalName']);
        self::assertSame('image/png', $image['mimeType']);
        self::assertSame(\strlen(self::PNG), $image['size']);
        self::assertSame('comment', $image['context']);
        self::assertSame(['id' => $carol->getId(), 'name' => 'Carol', 'avatar' => null], $image['uploadedBy']);
        $this->assertRecentUtcDate($image['createdAt'], $before);
        self::assertSame('/api/attachments/'.$image['id'], $image['url']);

        $row = $this->connection()->fetchAssociative('SELECT task_id, comment_id, context FROM attachment WHERE id = ?', [$image['id']]);
        self::assertSame(['task_id' => $task->getId(), 'comment_id' => $comment['id'], 'context' => 'comment'], $row);

        $logs = $this->uploadAttachment($comment['id'], 'logs.txt', 'some logs');
        self::assertSame('text/plain', $logs['mimeType']);

        $this->client->request('GET', '/api/tasks/'.$task->getId().'/comments');
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$image, $logs], $this->responseJson()[0]['attachments']);

        $this->client->request('GET', $image['url']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::PNG, $this->client->getInternalResponse()->getContent());
    }

    public function testOnlyTheAuthorAddsAttachmentsToAComment(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice);
        $this->loginAs('carol@example.com');
        $comment = $this->postComment($task, self::doc('Mine'));
        $this->loginAs('alice@example.com');

        $this->client->request('POST', '/api/comments/'.$comment['id'].'/attachments', ['anonymized' => '1'], ['file' => $this->uploadedFile('logs.txt', 'some logs')]);

        $this->assertJsonError(403);
        self::assertSame(0, $this->countAttachments($task));
    }

    /**
     * @return iterable<string, array{array<string, string>, bool}>
     */
    public static function invalidUploads(): iterable
    {
        yield 'no anonymization confirmation' => [[], true];
        yield 'anonymization refused' => [['anonymized' => '0'], true];
        yield 'no file' => [['anonymized' => '1'], false];
    }

    /**
     * @param array<string, string> $parameters
     */
    #[DataProvider('invalidUploads')]
    public function testAnInvalidUploadIsRefused(array $parameters, bool $withFile): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $this->loginAs('alice@example.com');
        $comment = $this->postComment($task, self::doc('Mine'));

        $files = $withFile ? ['file' => $this->uploadedFile('logs.txt', 'some logs')] : [];
        $this->client->request('POST', '/api/comments/'.$comment['id'].'/attachments', $parameters, $files);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->countAttachments($task));
    }

    // ---------------------------------------------------------------- edition

    public function testTheAuthorEditsTheirComment(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $this->loginAs('alice@example.com');
        $comment = $this->postComment($task, self::doc('First version'));
        $content = self::doc('Second version');

        $this->client->jsonRequest('PATCH', '/api/comments/'.$comment['id'], ['content' => $content]);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->responseJson();
        self::assertSame($comment['id'], $json['id']);
        self::assertSame($comment['author'], $json['author']);
        self::assertSame($content, $json['content']);
        self::assertSame($comment['createdAt'], $json['createdAt']);
        self::assertGreaterThan(new \DateTimeImmutable($comment['updatedAt']), new \DateTimeImmutable($json['updatedAt']));
        self::assertSame($content, $this->storedContentById($comment['id']));

        $this->client->request('GET', '/api/tasks/'.$task->getId().'/comments');
        self::assertSame([$json], $this->responseJson());
    }

    public function testOnlyTheAuthorEditsAComment(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice);
        $this->loginAs('carol@example.com');
        $comment = $this->postComment($task, self::doc('Mine'));
        // Not even the task creator.
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/comments/'.$comment['id'], ['content' => self::doc('Hijacked')]);

        $this->assertJsonError(403);
        self::assertSame(self::doc('Mine'), $this->storedContentById($comment['id']));
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidBodies')]
    public function testAnInvalidEditIsRefused(array $body): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $this->loginAs('alice@example.com');
        $comment = $this->postComment($task, self::doc('Mine'));

        $this->client->jsonRequest('PATCH', '/api/comments/'.$comment['id'], $body);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(self::doc('Mine'), $this->storedContentById($comment['id']));
    }

    public function testAnEditMayReferenceTheCommentsOwnAttachments(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $this->loginAs('alice@example.com');
        $comment = $this->postComment($task, self::doc('Screenshot below'));
        $image = $this->uploadAttachment($comment['id'], 'screen.png', self::PNG);
        $file = $this->uploadAttachment($comment['id'], 'logs.txt', 'some logs');
        $content = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Screenshot below']]],
            ['type' => 'image', 'attrs' => ['attachmentId' => $image['id']]],
            ['type' => 'attachment', 'attrs' => ['attachmentId' => $file['id'], 'name' => 'logs.txt']],
        ]];

        $json = $this->patchComment($comment['id'], $content);

        self::assertSame($content, $json['content']);
        self::assertSame([$image, $file], $json['attachments']);
        self::assertSame($content, $this->storedContentById($comment['id']));
    }

    public function testAnEditCannotReferenceAnotherCommentsAttachment(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $this->loginAs('alice@example.com');
        $other = $this->postComment($task, self::doc('Other'));
        $image = $this->uploadAttachment($other['id'], 'screen.png', self::PNG);
        $comment = $this->postComment($task, self::doc('Mine'));

        $this->client->jsonRequest('PATCH', '/api/comments/'.$comment['id'], ['content' => self::docWithImage('Stolen', $image['id'])]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(self::doc('Mine'), $this->storedContentById($comment['id']));
    }

    public function testAttachmentsNoLongerReferencedAreKept(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $this->loginAs('alice@example.com');
        $comment = $this->postComment($task, self::doc('Screenshot below'));
        $image = $this->uploadAttachment($comment['id'], 'screen.png', self::PNG);
        $this->patchComment($comment['id'], self::docWithImage('Screenshot below', $image['id']));

        $json = $this->patchComment($comment['id'], self::doc('No more screenshot'));

        self::assertSame([$image], $json['attachments']);
        self::assertSame(1, $this->countAttachments($task));
        $this->client->request('GET', $image['url']);
        self::assertResponseStatusCodeSame(200);
    }

    // ---------------------------------------------------------------- deletion

    public function testTheAuthorDeletesTheirCommentAndItsAttachments(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice);
        $this->loginAs('alice@example.com');
        $kept = $this->postComment($task, self::doc('Kept'));
        $keptFile = $this->uploadAttachment($kept['id'], 'kept.txt', 'kept');
        $this->loginAs('carol@example.com');
        $comment = $this->postComment($task, self::doc('Screenshot below'));
        $image = $this->uploadAttachment($comment['id'], 'screen.png', self::PNG);
        $file = $this->uploadAttachment($comment['id'], 'logs.txt', 'some logs');
        $this->patchComment($comment['id'], self::docWithImage('Screenshot below', $image['id']));
        $paths = [$this->attachmentPath($image['id']), $this->attachmentPath($file['id'])];
        $keptPath = $this->attachmentPath($keptFile['id']);

        $this->client->request('DELETE', '/api/comments/'.$comment['id']);

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', (string) $this->client->getResponse()->getContent());
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM comment WHERE id = ?', [$comment['id']]));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM attachment WHERE id IN (?, ?)', [$image['id'], $file['id']]));
        foreach ($paths as $path) {
            self::assertFileDoesNotExist($path);
        }
        self::assertFileExists($keptPath);

        $this->client->request('GET', '/api/tasks/'.$task->getId().'/comments');
        self::assertResponseStatusCodeSame(200);
        $list = $this->responseJson();
        self::assertSame([$kept['id']], array_column($list, 'id'));
        self::assertSame([$keptFile], $list[0]['attachments']);
        $this->client->request('GET', $image['url']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testOnlyTheAuthorDeletesAComment(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice);
        $this->loginAs('carol@example.com');
        $comment = $this->postComment($task, self::doc('Mine'));
        $file = $this->uploadAttachment($comment['id'], 'logs.txt', 'some logs');
        $path = $this->attachmentPath($file['id']);
        // Not even the task creator.
        $this->loginAs('alice@example.com');

        $this->client->request('DELETE', '/api/comments/'.$comment['id']);

        $this->assertJsonError(403);
        self::assertSame(1, $this->countComments($task));
        self::assertSame(1, $this->countAttachments($task));
        self::assertFileExists($path);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array<string, mixed>
     */
    private static function doc(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function docWithImage(string $text, int $attachmentId): array
    {
        return ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]],
            ['type' => 'image', 'attrs' => ['attachmentId' => $attachmentId]],
        ]];
    }

    /**
     * @param array<string, mixed> $content
     *
     * @return array<string, mixed>
     */
    private function postComment(Task $task, array $content): array
    {
        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/comments', ['content' => $content]);
        self::assertResponseStatusCodeSame(201);

        return $this->responseJson();
    }

    /**
     * @param array<string, mixed> $content
     *
     * @return array<string, mixed>
     */
    private function patchComment(int $commentId, array $content): array
    {
        $this->client->jsonRequest('PATCH', '/api/comments/'.$commentId, ['content' => $content]);
        self::assertResponseStatusCodeSame(200);

        return $this->responseJson();
    }

    /**
     * @return array<string, mixed>
     */
    private function uploadAttachment(int $commentId, string $name, string $content): array
    {
        $this->client->request('POST', '/api/comments/'.$commentId.'/attachments', ['anonymized' => '1'], ['file' => $this->uploadedFile($name, $content)]);
        self::assertResponseStatusCodeSame(201);

        return $this->responseJson();
    }

    private function uploadedFile(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'kanbai-upload-');
        self::assertNotFalse($path);
        file_put_contents($path, $content);
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    private function assertApprovals(Task $task, int $count, bool $readyForWork): void
    {
        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);
        $json = $this->responseJson();
        self::assertSame($count, $json['approvalCount']);
        self::assertSame($readyForWork, $json['readyForWork']);
    }

    private function assertJsonError(int $status): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
    }

    private function assertRecentUtcDate(mixed $value, \DateTimeImmutable $before): void
    {
        self::assertIsString($value);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|\+00:00)$/', $value);
        $date = new \DateTimeImmutable($value);
        self::assertGreaterThanOrEqual($before, $date);
        self::assertLessThanOrEqual(new \DateTimeImmutable('+5 seconds'), $date);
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
     * A task of a new team and type (associated, with the given approval rule) and a new project;
     * names get random suffixes since they are unique.
     */
    private function persistTask(Developer $creator, int $requiredApprovals = 2): Task
    {
        $suffix = bin2hex(random_bytes(6));
        $project = new Project('Project '.$suffix);
        $team = new Team('Team '.$suffix);
        $type = new TaskType('Type '.$suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $task = new Task('Fix the login page', $project, $team, $type, $this->managed($creator));
        foreach ([$project, $team, $type, $association, $task] as $entity) {
            $this->entityManager()->persist($entity);
        }
        $this->entityManager()->flush();

        return $task;
    }

    /**
     * @param array<string, mixed> $content
     */
    private function persistComment(Task $task, Developer $author, array $content): Comment
    {
        $comment = new Comment($this->managedTask($task), $this->managed($author), $content);
        $this->entityManager()->persist($comment);
        $this->entityManager()->flush();

        return $comment;
    }

    private function managed(Developer $developer): Developer
    {
        $managed = $this->entityManager()->find(Developer::class, $developer->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function managedTask(Task $task): Task
    {
        $managed = $this->entityManager()->find(Task::class, $task->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function attachmentPath(int $attachmentId): string
    {
        $attachment = $this->entityManager()->find(Attachment::class, $attachmentId);
        self::assertNotNull($attachment);
        $path = $this->storage()->path($attachment);
        self::assertFileExists($path);

        return $path;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function storedContent(Comment $comment): ?array
    {
        return $this->storedContentById((int) $comment->getId());
    }

    /**
     * @return array<string, mixed>|null
     */
    private function storedContentById(int $commentId): ?array
    {
        $content = $this->connection()->fetchOne('SELECT content FROM comment WHERE id = ?', [$commentId]);
        self::assertIsString($content);

        return json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
    }

    private function countComments(Task $task): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM comment WHERE task_id = ?', [$task->getId()]);
    }

    private function countAttachments(Task $task): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM attachment WHERE task_id = ?', [$task->getId()]);
    }

    private function storage(): AttachmentStorage
    {
        return static::getContainer()->get(AttachmentStorage::class);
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
