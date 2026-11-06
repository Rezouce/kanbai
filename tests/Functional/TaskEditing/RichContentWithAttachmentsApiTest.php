<?php

namespace App\Tests\Functional\TaskEditing;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Service\Developer\DeveloperRegistration;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * TASK 086: the rich text editor flow, as the SPA performs it.
 *
 * 1. The editor uploads a file with POST /api/tasks/{id}/attachments (multipart "file",
 *    "anonymized" = "1" after the confirmation, "context" = "description" or "dod").
 * 2. It inserts an image node {type: 'image', attrs: {attachmentId, alt, title}} or a file node
 *    {type: 'attachment', attrs: {attachmentId, name}} referencing the new attachment.
 * 3. PATCH /api/tasks/{id} saves the TipTap JSON (description and/or DoD).
 * 4. GET /api/tasks/{id} returns exactly the saved documents (round trip), whose attachments can
 *    be downloaded.
 *
 * The documents below are in the exact shape TipTap 3 emits with the editor extensions
 * (attrs with their defaults, "marks" before "text").
 */
final class RichContentWithAttachmentsApiTest extends WebTestCase
{
    use TestStorageDirectoryTrait;

    private const string PASSWORD = 'S3cret-password!';
    /** Smallest valid PNG (1x1 transparent pixel). */
    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\x00\x01\x00\x00\x05\x00\x01\r\n-\xb4\x00\x00\x00\x00IEND\xaeB`\x82";

    private KernelBrowser $client;
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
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

    public function testADescriptionAndADodWithImagesAndFilesUploadedFromTheEditorRoundTripExactly(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $this->loginAs('alice@example.com');

        $descriptionImage = $this->uploadTo($task, $this->upload(self::PNG, 'login-error.png'), 'description');
        $descriptionFile = $this->uploadTo($task, $this->upload('stack trace', 'trace.txt'), 'description');
        $dodImage = $this->uploadTo($task, $this->upload(self::PNG, 'expected.png'), 'dod');

        $description = ['type' => 'doc', 'content' => [
            ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Contexte']]],
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'marks' => [['type' => 'bold']], 'text' => 'Les utilisateurs '],
                ['type' => 'text', 'marks' => [['type' => 'italic']], 'text' => 'ne peuvent pas'],
                ['type' => 'text', 'text' => ' se connecter, voir '],
                ['type' => 'text', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://tracker.example.com/42', 'target' => '_blank', 'rel' => 'noopener noreferrer nofollow', 'class' => null, 'title' => null]]], 'text' => 'le ticket'],
            ]],
            ['type' => 'image', 'attrs' => ['attachmentId' => $descriptionImage['id'], 'alt' => 'login-error.png', 'title' => null]],
            ['type' => 'orderedList', 'attrs' => ['start' => 1, 'type' => null], 'content' => [
                ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Ouvrir la page']]]]],
                ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Saisir « é&<b> »']]]]],
            ]],
            ['type' => 'blockquote', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Ça marchait hier.']]]]],
            ['type' => 'codeBlock', 'attrs' => ['language' => null], 'content' => [['type' => 'text', 'text' => "Error: 500\n  at login()"]]],
            ['type' => 'attachment', 'attrs' => ['attachmentId' => $descriptionFile['id'], 'name' => 'trace.txt']],
        ]];
        $dod = ['type' => 'doc', 'content' => [
            ['type' => 'bulletList', 'content' => [
                ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'marks' => [['type' => 'code']], 'text' => 'login()'], ['type' => 'text', 'text' => ' répond 200']]]]],
                ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'marks' => [['type' => 'underline'], ['type' => 'strike']], 'text' => 'Écran conforme']]]]],
            ]],
            ['type' => 'image', 'attrs' => ['attachmentId' => $dodImage['id'], 'alt' => null, 'title' => null]],
            ['type' => 'horizontalRule'],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'ligne 1'], ['type' => 'hardBreak'], ['type' => 'text', 'text' => 'ligne 2']]],
        ]];

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['description' => $description, 'dod' => $dod]);
        self::assertResponseStatusCodeSame(200);
        $saved = $this->responseJson();
        self::assertSame($description, $saved['description']);
        self::assertSame($dod, $saved['dod']);

        // Reload, as the SPA does after a save or on the next visit.
        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);
        $reloaded = $this->responseJson();
        self::assertSame($description, $reloaded['description']);
        self::assertSame($dod, $reloaded['dod']);

        // Saving the reloaded documents again changes nothing.
        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['description' => $reloaded['description'], 'dod' => $reloaded['dod']]);
        self::assertResponseStatusCodeSame(200);
        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertSame($description, $this->responseJson()['description']);
        self::assertSame($dod, $this->responseJson()['dod']);

        // The uploaded attachments are listed with their context, and the image can be displayed.
        $byId = [];
        foreach ($reloaded['attachments'] as $attachment) {
            $byId[$attachment['id']] = $attachment['context'];
        }
        self::assertSame('description', $byId[$descriptionImage['id']] ?? null);
        self::assertSame('description', $byId[$descriptionFile['id']] ?? null);
        self::assertSame('dod', $byId[$dodImage['id']] ?? null);

        $this->client->request('GET', $descriptionImage['url']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::PNG, $this->client->getInternalResponse()->getContent());
    }

    public function testAnImageUploadedForTheDodCanOnlyBeUsedInTheDod(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $this->loginAs('alice@example.com');
        $dodImage = $this->uploadTo($task, $this->upload(self::PNG, 'expected.png'), 'dod');
        $document = ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['attachmentId' => $dodImage['id'], 'alt' => null, 'title' => null]]]];

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['description' => $document]);
        self::assertResponseStatusCodeSame(422);

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['dod' => $document]);
        self::assertResponseStatusCodeSame(200);
        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertNull($this->responseJson()['description']);
        self::assertSame($document, $this->responseJson()['dod']);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array<mixed> the attachment JSON
     */
    private function uploadTo(Task $task, UploadedFile $file, string $context): array
    {
        $this->client->request('POST', '/api/tasks/'.$task->getId().'/attachments', ['anonymized' => '1', 'context' => $context], ['file' => $file]);
        self::assertResponseStatusCodeSame(201);
        $json = $this->responseJson();
        self::assertIsInt($json['id']);
        self::assertSame($context, $json['context']);

        return $json;
    }

    private function upload(string $content, string $originalName): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'kanbai-086-upload-');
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
     * Fixtures must be created before the first request (the kernel is rebooted between requests).
     */
    private function persistTask(Developer $creator): Task
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $unique = bin2hex(random_bytes(4));
        $project = new Project('Task 086 project '.$unique);
        $team = new Team('Task 086 team '.$unique);
        $type = new TaskType('Task 086 type '.$unique);
        $task = new Task('Fix the login page', $project, $team, $type, $creator);
        foreach ([$project, $team, $type, $task] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();

        return $task;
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
