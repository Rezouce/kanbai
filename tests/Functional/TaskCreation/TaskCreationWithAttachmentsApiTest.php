<?php

namespace App\Tests\Functional\TaskCreation;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * TASK 113: images and files from the task creation form, two-step creation (see "Task
 * creation with attachments" in docs/api.md), through the API the backlog form calls.
 *
 * The backend refuses any image / file reference in a new task (RichTextValidator: an image is
 * an attachment of the same task), so the form creates the task in two steps:
 *
 * 1. on the first image / file added (after the anonymization confirmation), POST /api/tasks
 *    with the required fields of the form (title, teamId, typeId, project, storyPoints?) and no
 *    file reference: the DRAFT, an ordinary task (status todo, top of the backlog);
 * 2. every image / file is uploaded with POST /api/tasks/{draftId}/attachments (multipart
 *    "file", "anonymized" = "1", "context" = "description" | "dod"), then referenced by an
 *    image / attachment node of the editor;
 * 3a. "Créer la tâche": PATCH /api/tasks/{draftId} {title, description, dod, storyPoints}
 *    saves the final content; GET /api/tasks/{draftId} returns exactly the saved documents;
 * 3b. "Annuler" (or leaving the page): DELETE /api/tasks/{draftId} {"confirmed": true}: the
 *    draft never took part in a sprint, so it is PHYSICALLY deleted with its attachments (rows
 *    and files, TASK 034): no task, no attachment row, no stored file is left.
 *
 * Without any image / file, the creation stays a single POST /api/tasks (TASK 085).
 */
final class TaskCreationWithAttachmentsApiTest extends WebTestCase
{
    use TestStorageDirectoryTrait;

    private const string PASSWORD = 'S3cret-password!';
    /** Smallest valid PNG (1x1 transparent pixel). */
    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\x00\x01\x00\x00\x05\x00\x01\r\n-\xb4\x00\x00\x00\x00IEND\xaeB`\x82";

    private KernelBrowser $client;
    private string $suffix;
    private Team $team;
    private TaskType $type;
    private Project $project;
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
        $this->register('bob-'.$this->suffix.'@example.com', 'Bob');

        // Fixtures before the first request (the kernel is rebooted between requests).
        $entityManager = $this->entityManager();
        $this->team = new Team('Task 113 team '.$this->suffix);
        $this->type = new TaskType('Task 113 type '.$this->suffix);
        $this->project = new Project('Task 113 project '.$this->suffix);
        $association = new TeamTaskType($this->team, $this->type);
        $association->changeRequiredApprovals(1);
        foreach ([$this->team, $this->type, $this->project, $association] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();

        $this->loginAs('bob-'.$this->suffix.'@example.com');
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

    // ---------------------------------------------------------------- cancellation

    public function testACancelledCreationLeavesNoTaskNorAttachment(): void
    {
        $attachmentsBefore = $this->countAllAttachments();

        $draft = $this->createDraft();
        // The draft alone is persisted: one task, no attachment yet.
        self::assertSame([$draft['id']], $this->taskIdsOfTeam());
        self::assertSame([], $this->attachmentIdsOf($draft['id']));
        self::assertNull($draft['description']);
        self::assertNull($draft['dod']);

        $image = $this->uploadTo($draft['id'], $this->upload(self::PNG, 'login-error.png'), 'description');
        $file = $this->uploadTo($draft['id'], $this->upload('stack trace', 'trace.txt'), 'dod');
        self::assertSame([$image['id'], $file['id']], $this->attachmentIdsOf($draft['id']));
        self::assertCount(2, $this->storedFiles());

        // « Annuler »: the form deletes its draft.
        $this->client->jsonRequest('DELETE', '/api/tasks/'.$draft['id'], ['confirmed' => true]);
        self::assertResponseStatusCodeSame(204);

        // Nothing is left: no task, no attachment row, no stored file.
        self::assertSame([], $this->taskIdsOfTeam());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM task WHERE id = ?', [$draft['id']]));
        self::assertSame([], $this->attachmentIdsOf($draft['id']));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM attachment WHERE id IN (?, ?)', [$image['id'], $file['id']]));
        self::assertSame($attachmentsBefore, $this->countAllAttachments());
        self::assertSame([], $this->storedFiles());
        $this->assertNoOrphanAttachment();

        $this->client->request('GET', '/api/tasks/'.$draft['id']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $image['url']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/api/teams/'.$this->team->getId().'/backlog');
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->responseJson()['items']);
    }

    public function testACreationCancelledAfterARefusedUploadLeavesNothing(): void
    {
        $draft = $this->createDraft();
        // An upload without the anonymization confirmation is refused: nothing stored.
        $this->client->request('POST', '/api/tasks/'.$draft['id'].'/attachments', ['context' => 'description'], ['file' => $this->upload('secret', 'secret.txt')]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->attachmentIdsOf($draft['id']));

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$draft['id'], ['confirmed' => true]);
        self::assertResponseStatusCodeSame(204);

        self::assertSame([], $this->taskIdsOfTeam());
        self::assertSame([], $this->storedFiles());
        $this->assertNoOrphanAttachment();
    }

    // ---------------------------------------------------------------- creation

    public function testTheRichContentIsReadBackAfterTheCreation(): void
    {
        $draft = $this->createDraft();
        $image = $this->uploadTo($draft['id'], $this->upload(self::PNG, 'login-error.png'), 'description');
        $file = $this->uploadTo($draft['id'], $this->upload('stack trace', 'trace.txt'), 'description');
        $dodImage = $this->uploadTo($draft['id'], $this->upload(self::PNG, 'expected.png'), 'dod');
        self::assertSame('description', $image['context']);
        self::assertSame('dod', $dodImage['context']);

        // Documents in the exact shape TipTap 3 emits (attrs with their defaults).
        $description = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'marks' => [['type' => 'bold']], 'text' => 'Erreur'],
                ['type' => 'text', 'text' => ' à la connexion « é&<b> » :'],
            ]],
            ['type' => 'image', 'attrs' => ['attachmentId' => $image['id'], 'alt' => 'login-error.png', 'title' => null]],
            ['type' => 'attachment', 'attrs' => ['attachmentId' => $file['id'], 'name' => 'trace.txt']],
        ]];
        $dod = ['type' => 'doc', 'content' => [
            ['type' => 'bulletList', 'content' => [
                ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Écran conforme']]]]],
            ]],
            ['type' => 'image', 'attrs' => ['attachmentId' => $dodImage['id'], 'alt' => null, 'title' => null]],
        ]];

        // « Créer la tâche »: the final content is saved on the draft.
        $this->client->jsonRequest('PATCH', '/api/tasks/'.$draft['id'], [
            'title' => 'Fix login',
            'description' => $description,
            'dod' => $dod,
            'storyPoints' => 2,
        ]);
        self::assertResponseStatusCodeSame(200);
        $saved = $this->responseJson();
        self::assertSame($draft['id'], $saved['id']);
        self::assertSame($description, $saved['description']);
        self::assertSame($dod, $saved['dod']);

        // Read back, as the SPA does when the task is opened.
        $this->client->request('GET', '/api/tasks/'.$draft['id']);
        self::assertResponseStatusCodeSame(200);
        $reloaded = $this->responseJson();
        self::assertSame('Fix login', $reloaded['title']);
        self::assertSame($description, $reloaded['description']);
        self::assertSame($dod, $reloaded['dod']);
        self::assertEqualsWithDelta(2.0, $reloaded['storyPoints'], 0.000001);
        self::assertSame('todo', $reloaded['status']);
        self::assertSame([], $reloaded['assignees']);
        $contexts = [];
        foreach ($reloaded['attachments'] as $attachment) {
            $contexts[$attachment['id']] = $attachment['context'];
        }
        self::assertSame([$image['id'] => 'description', $file['id'] => 'description', $dodImage['id'] => 'dod'], $contexts);

        // The image can be displayed, the file downloaded: bytes unchanged.
        $this->client->request('GET', $image['url']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::PNG, $this->client->getInternalResponse()->getContent());
        $this->client->request('GET', $file['url']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('stack trace', $this->client->getInternalResponse()->getContent());

        // A single task was created, first in the backlog.
        self::assertSame([$draft['id']], $this->taskIdsOfTeam());
        $this->client->request('GET', '/api/teams/'.$this->team->getId().'/backlog');
        self::assertSame([$draft['id']], array_column($this->responseJson()['items'], 'id'));
        $this->assertNoOrphanAttachment();
    }

    public function testTheDraftCannotReferenceAFileBeforeItIsUploaded(): void
    {
        // The reason for the two steps: a new task cannot reference any attachment.
        $this->client->jsonRequest('POST', '/api/tasks', [
            'title' => 'Fix login',
            'teamId' => $this->team->getId(),
            'typeId' => $this->type->getId(),
            'projectId' => $this->project->getId(),
            'description' => ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['attachmentId' => 1]]]],
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->taskIdsOfTeam());
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Step 1: the draft, created with the required fields of the form only.
     *
     * @return array<mixed>
     */
    private function createDraft(): array
    {
        $this->client->jsonRequest('POST', '/api/tasks', [
            'title' => 'Fix login (draft)',
            'teamId' => $this->team->getId(),
            'typeId' => $this->type->getId(),
            'projectId' => $this->project->getId(),
            'description' => null,
            'dod' => null,
            'storyPoints' => null,
        ]);
        self::assertResponseStatusCodeSame(201);
        $draft = $this->responseJson();
        self::assertIsInt($draft['id']);
        self::assertSame('todo', $draft['status']);

        return $draft;
    }

    /**
     * @return array<mixed>
     */
    private function uploadTo(int $taskId, UploadedFile $file, string $context): array
    {
        $this->client->request('POST', '/api/tasks/'.$taskId.'/attachments', ['anonymized' => '1', 'context' => $context], ['file' => $file]);
        self::assertResponseStatusCodeSame(201);

        return $this->responseJson();
    }

    private function upload(string $content, string $originalName): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'kanbai-113-upload-');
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
     * @return list<int>
     */
    private function taskIdsOfTeam(): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM task WHERE team_id = ? ORDER BY id', [$this->team->getId()]));
    }

    /**
     * @return list<int>
     */
    private function attachmentIdsOf(int $taskId): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM attachment WHERE task_id = ? ORDER BY id', [$taskId]));
    }

    private function countAllAttachments(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM attachment');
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

    /** app:attachments:check-orphans: no file without row, no row without file. */
    private function assertNoOrphanAttachment(): void
    {
        $application = new Application($this->client->getKernel());
        $tester = new CommandTester($application->find('app:attachments:check-orphans'));
        $tester->execute([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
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
