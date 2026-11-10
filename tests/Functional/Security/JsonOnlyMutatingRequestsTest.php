<?php

namespace App\Tests\Functional\Security;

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
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * TASK 132: CSRF defense in depth of the session-authenticated JSON API.
 *
 * The session cookie is SameSite=Lax and HttpOnly (AuthenticationTest). On top of that, a
 * mutating request (POST, PUT, PATCH, DELETE) on /api that carries a body must declare
 * "Content-Type: application/json": the content types a cross-site HTML form can send
 * (application/x-www-form-urlencoded, multipart/form-data, text/plain) are refused with
 * 415 {"error": non-empty string}, before any controller runs (nothing is written).
 * A cross-origin page can only send application/json with a CORS preflight, which the API
 * never grants. No CSRF token.
 *
 * - "Carries a body": non-empty raw content, form fields or uploaded files. A mutating request
 *   without body (e.g. POST /api/tasks/{id}/approval, DELETE /api/tasks/{id}) is not concerned.
 * - application/json is accepted with parameters (charset).
 * - The upload routes, which accept multipart forms by design, are exempted: task attachment
 *   upload, attachment replacement, comment attachment upload, avatar, invitation acceptance.
 */
final class JsonOnlyMutatingRequestsTest extends WebTestCase
{
    use TestStorageDirectoryTrait;

    private const string PASSWORD = 'S3cret-password!';
    /** Smallest valid PNG (1x1 transparent pixel). */
    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\x00\x01\x00\x00\x05\x00\x01\r\n-\xb4\x00\x00\x00\x00IEND\xaeB`\x82";
    private const string MULTIPART = 'multipart/form-data; boundary=----KanbaiBoundary132';

    private KernelBrowser $client;
    private string $suffix;
    private Developer $alice;
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->register('alice@example.com', 'Alice');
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

    // ------------------------------------------------------------- refused form-like bodies

    public function testAFormEncodedTaskCreationWithASessionCookieIsRefused(): void
    {
        [$team, $type, $project] = $this->persistCreationContext();
        $this->loginAs('alice@example.com');
        self::assertNotEmpty($this->client->getCookieJar()->all(), 'The session cookie must be sent.');

        // What a hidden auto-submitted HTML form of a third-party site sends.
        $this->client->request('POST', '/api/tasks', [
            'title' => 'Forged task', 'teamId' => (string) $team->getId(), 'typeId' => (string) $type->getId(), 'projectId' => (string) $project->getId(),
        ], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']);

        $this->assertRefusedMediaType();
        self::assertSame(0, $this->countTasks($team));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function formLikeRawBodies(): iterable
    {
        yield 'url-encoded raw body' => ['application/x-www-form-urlencoded', 'title=Forged+task&teamId=%TEAM%&typeId=%TYPE%&projectId=%PROJECT%'];
        // <form enctype="text/plain"> can forge a JSON-looking body.
        yield 'text/plain carrying JSON' => ['text/plain', '{"title":"Forged task","teamId":%TEAM%,"typeId":%TYPE%,"projectId":%PROJECT%}'];
        yield 'multipart outside an upload route' => [self::MULTIPART, "------KanbaiBoundary132\r\nContent-Disposition: form-data; name=\"title\"\r\n\r\nForged task\r\n------KanbaiBoundary132--\r\n"];
    }

    #[DataProvider('formLikeRawBodies')]
    public function testAFormLikeRawBodyIsRefused(string $contentType, string $body): void
    {
        [$team, $type, $project] = $this->persistCreationContext();
        $this->loginAs('alice@example.com');

        $body = strtr($body, ['%TEAM%' => (string) $team->getId(), '%TYPE%' => (string) $type->getId(), '%PROJECT%' => (string) $project->getId()]);
        $this->client->request('POST', '/api/tasks', [], [], ['CONTENT_TYPE' => $contentType], $body);

        $this->assertRefusedMediaType();
        self::assertSame(0, $this->countTasks($team));
    }

    public function testAMultipartFormWithFieldsOutsideAnUploadRouteIsRefused(): void
    {
        [$team, $type, $project] = $this->persistCreationContext();
        $this->loginAs('alice@example.com');

        $this->client->request('POST', '/api/tasks', [
            'title' => 'Forged task', 'teamId' => (string) $team->getId(), 'typeId' => (string) $type->getId(), 'projectId' => (string) $project->getId(),
        ], [], ['CONTENT_TYPE' => self::MULTIPART]);

        $this->assertRefusedMediaType();
        self::assertSame(0, $this->countTasks($team));
    }

    public function testAMissingContentTypeWithABodyIsRefused(): void
    {
        [$team, $type, $project] = $this->persistCreationContext();
        $this->loginAs('alice@example.com');

        // An empty CONTENT_TYPE: without it, Request::create() would default to a form type.
        $this->client->request('POST', '/api/tasks', [], [], ['CONTENT_TYPE' => ''], (string) json_encode([
            'title' => 'Forged task', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId(),
        ]));

        $this->assertRefusedMediaType();
        self::assertSame(0, $this->countTasks($team));
    }

    public function testTheRuleAlsoCoversPatch(): void
    {
        $this->loginAs('alice@example.com');

        $this->client->request('PATCH', '/api/me', ['name' => 'Mallory'], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']);

        $this->assertRefusedMediaType();
        $this->entityManager()->clear();
        $reloaded = $this->entityManager()->find(Developer::class, $this->alice->getId());
        self::assertNotNull($reloaded);
        self::assertSame('Alice', $reloaded->getName());
    }

    // ------------------------------------------------------------- accepted requests

    public function testAJsonTaskCreationStillWorks(): void
    {
        [$team, $type, $project] = $this->persistCreationContext();
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks', [
            'title' => 'Legit task', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId(),
        ]);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame('Legit task', $this->responseJson()['title'] ?? null);
        self::assertSame(1, $this->countTasks($team));
    }

    public function testAJsonContentTypeWithACharsetIsAccepted(): void
    {
        [$team, $type, $project] = $this->persistCreationContext();
        $this->loginAs('alice@example.com');

        $this->client->request('POST', '/api/tasks', [], [], ['CONTENT_TYPE' => 'application/json; charset=utf-8'], (string) json_encode([
            'title' => 'Legit task', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId(),
        ]));

        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $this->countTasks($team));
    }

    public function testAMutatingRequestWithoutBodyIsNotConcerned(): void
    {
        $this->loginAs('alice@example.com');

        // KernelBrowser (like some clients) sends a form Content-Type by default, without body.
        $this->client->request('DELETE', '/api/tasks/999999999', [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']);

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $this->responseJson());
    }

    // ------------------------------------------------------------- upload routes (exempted)

    public function testAMultipartTaskAttachmentUploadIsStillAccepted(): void
    {
        $task = $this->persistTask();
        $this->loginAs('alice@example.com');

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/attachments', ['anonymized' => '1'], ['file' => $this->upload('Hello Kanbai', 'notes.txt')], ['CONTENT_TYPE' => self::MULTIPART]);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame('notes.txt', $this->responseJson()['originalName'] ?? null);
    }

    public function testAMultipartAttachmentReplacementIsStillAccepted(): void
    {
        $task = $this->persistTask();
        $old = $this->storage()->storeForTask($task, $this->alice, 'v1.txt', 'version 1');
        $this->loginAs('alice@example.com');

        $this->client->request('POST', '/api/attachments/'.$old->getId().'/replace', ['anonymized' => '1'], ['file' => $this->upload('version 2!', 'v2.txt')], ['CONTENT_TYPE' => self::MULTIPART]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('v2.txt', $this->responseJson()['originalName'] ?? null);
    }

    public function testAMultipartAvatarUploadIsStillAccepted(): void
    {
        $this->loginAs('alice@example.com');
        $file = new UploadedFile($this->temporaryFile(self::PNG), 'avatar.png', 'image/png', null, true);

        $this->client->request('POST', '/api/me/avatar', [], ['avatar' => $file], ['CONTENT_TYPE' => self::MULTIPART]);

        self::assertResponseStatusCodeSame(200);
        self::assertIsString($this->responseJson()['avatar'] ?? null);
    }

    // ------------------------------------------------------------- helpers

    private function assertRefusedMediaType(): void
    {
        self::assertResponseStatusCodeSame(415);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->responseJson();
        self::assertArrayHasKey('error', $json);
        self::assertIsString($json['error']);
        self::assertNotSame('', trim($json['error']));
    }

    /**
     * A team, a type associated with it and a project, for POST /api/tasks.
     *
     * @return array{Team, TaskType, Project}
     */
    private function persistCreationContext(): array
    {
        $entityManager = $this->entityManager();
        $team = new Team('Task 132 team '.$this->suffix);
        $type = new TaskType('Task 132 type '.$this->suffix);
        $project = new Project('Task 132 project '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(1);
        foreach ([$team, $type, $project, $association] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();

        return [$team, $type, $project];
    }

    /** A task created by Alice, outside any sprint, whose type is associated with its team. */
    private function persistTask(): Task
    {
        [$team, $type, $project] = $this->persistCreationContext();
        $task = new Task('Fix the login page', $project, $team, $type, $this->alice);
        $this->entityManager()->persist($task);
        $this->entityManager()->flush();

        return $task;
    }

    private function upload(string $content, string $originalName): UploadedFile
    {
        return new UploadedFile($this->temporaryFile($content), $originalName, null, null, true);
    }

    private function temporaryFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'kanbai-132-upload-');
        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->temporaryFiles[] = $path;

        return $path;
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

    private function countTasks(Team $team): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM task WHERE team_id = ?', [$team->getId()]);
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
