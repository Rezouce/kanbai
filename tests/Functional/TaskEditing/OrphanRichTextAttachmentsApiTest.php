<?php

namespace App\Tests\Functional\TaskEditing;

use App\Entity\Attachment;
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
 * TASK 197: no orphan file left by the rich text editor (description and DoD of a task).
 *
 * 1. Saving: a PATCH /api/tasks/{id} that carries "description" and/or "dod" deletes, once the
 *    change is committed, the attachments of the task in the "description" / "dod" contexts that
 *    are referenced neither by the (new) description nor by the (new) DoD: row AND stored file.
 *    Attachments of the "task" context, attachments still referenced, and attachments of other
 *    tasks are kept. This cleanup is not a content change of its own: it never resets the
 *    approvals (the saved content change itself follows TASK 031).
 *
 * 2. Cancelling an edition: POST /api/tasks/{id}/attachments/discard {"attachmentIds": [int]}
 *    -> 204. For each listed id, an attachment of THIS task, in the "description" or "dod"
 *    context, referenced neither by the description, nor by the DoD, nor by a comment, is
 *    deleted (row, then file). Any other id (unknown, another task, "task" context, still
 *    referenced) is silently ignored (204, kept). Approvals are never reset (Kanbai.md §15:
 *    removing a file that was never saved in the content is not a content change).
 *    A body without an "attachmentIds" list of integers -> 422.
 */
final class OrphanRichTextAttachmentsApiTest extends WebTestCase
{
    use TestStorageDirectoryTrait;

    private const string PASSWORD = 'S3cret-password!';
    /** Smallest valid PNG (1x1 transparent pixel). */
    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\x00\x01\x00\x00\x05\x00\x01\r\n-\xb4\x00\x00\x00\x00IEND\xaeB`\x82";

    private KernelBrowser $client;
    private string $suffix;
    private Developer $alice;
    private Developer $bob;
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->register('alice@example.com', 'Alice');
        $this->bob = $this->register('bob@example.com', 'Bob');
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

    // ---------------------------------------------------------------- saving

    public function testADescriptionImageUploadedThenAbsentFromTheSavedDescriptionIsDeleted(): void
    {
        $task = $this->persistTask();
        $this->loginAs('alice@example.com');
        $orphan = $this->uploadTo($task, 'description', 'screen.png');
        $orphanPath = $this->pathOf($orphan);
        self::assertFileExists($orphanPath);

        // The image was inserted, then removed before saving: the saved description does not reference it.
        $this->patch($task, ['description' => self::doc('Only text in the end')]);

        self::assertFalse($this->rowExists($orphan), 'The orphan attachment row is deleted.');
        self::assertFileDoesNotExist($orphanPath, 'The orphan file is deleted.');
        self::assertNotContains($orphan, $this->listedAttachmentIds($task));
    }

    public function testReferencedTaskContextAndOtherTasksAttachmentsAreKept(): void
    {
        $task = $this->persistTask();
        $other = $this->persistTask();
        $direct = $this->storage()->storeForTask($this->managedTask($task), $this->managed($this->bob), 'direct.txt', 'direct');
        $otherOrphan = $this->storage()->storeForDescription($this->managedTask($other), $this->managed($this->bob), 'other.png', self::PNG);
        $this->loginAs('alice@example.com');
        $kept = $this->uploadTo($task, 'description', 'kept.png');
        $dropped = $this->uploadTo($task, 'description', 'dropped.png');
        $dodImage = $this->uploadTo($task, 'dod', 'expected.png');
        $this->patch($task, ['dod' => self::docWithImage('Expected screen', $dodImage)]);
        $droppedPath = $this->pathOf($dropped);

        $this->patch($task, ['description' => self::docWithImage('The error', $kept)]);

        self::assertTrue($this->rowExists($kept), 'Referenced by the description: kept.');
        self::assertFileExists($this->pathOf($kept));
        self::assertTrue($this->rowExists($dodImage), 'Referenced by the DoD: kept.');
        self::assertFileExists($this->pathOf($dodImage));
        self::assertTrue($this->rowExists((int) $direct->getId()), 'Task context: kept.');
        self::assertFileExists($this->pathOf((int) $direct->getId()));
        self::assertTrue($this->rowExists((int) $otherOrphan->getId()), 'Another task: kept.');
        self::assertFalse($this->rowExists($dropped));
        self::assertFileDoesNotExist($droppedPath);
    }

    public function testSavingTheDodAlsoRemovesAnOrphanImageOfTheDescriptionContext(): void
    {
        $task = $this->persistTask();
        $this->loginAs('alice@example.com');
        $descriptionOrphan = $this->uploadTo($task, 'description', 'screen.png');
        $dodOrphan = $this->uploadTo($task, 'dod', 'expected.png');
        $descriptionPath = $this->pathOf($descriptionOrphan);
        $dodPath = $this->pathOf($dodOrphan);

        $this->patch($task, ['dod' => self::doc('New DoD')]);

        self::assertFalse($this->rowExists($descriptionOrphan));
        self::assertFalse($this->rowExists($dodOrphan));
        self::assertFileDoesNotExist($descriptionPath);
        self::assertFileDoesNotExist($dodPath);
    }

    public function testAnImageRemovedFromTheSavedDescriptionIsDeleted(): void
    {
        $task = $this->persistTask();
        $this->loginAs('alice@example.com');
        $image = $this->uploadTo($task, 'description', 'screen.png');
        $this->patch($task, ['description' => self::docWithImage('The error', $image)]);
        $path = $this->pathOf($image);

        $this->patch($task, ['description' => self::doc('No more image')]);

        self::assertFalse($this->rowExists($image));
        self::assertFileDoesNotExist($path);
    }

    // ---------------------------------------------------------------- discarding (cancel)

    public function testDiscardingUnsavedUploadsDeletesThemWithoutResettingTheApprovals(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob]);
        $this->loginAs('alice@example.com');
        $image = $this->uploadTo($task, 'description', 'screen.png');
        $file = $this->uploadTo($task, 'dod', 'expected.png');
        $paths = [$this->pathOf($image), $this->pathOf($file)];
        self::assertSame(1, $this->countApprovals($task), 'Adding keeps the approvals.');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/attachments/discard', ['attachmentIds' => [$image, $file]]);

        self::assertResponseStatusCodeSame(204);
        self::assertFalse($this->rowExists($image));
        self::assertFalse($this->rowExists($file));
        foreach ($paths as $path) {
            self::assertFileDoesNotExist($path);
        }
        self::assertSame(1, $this->countApprovals($task), 'Discarding a never saved file is not a content change.');
    }

    public function testDiscardingIgnoresReferencedTaskContextUnknownAndForeignAttachments(): void
    {
        $task = $this->persistTask();
        $other = $this->persistTask();
        $direct = $this->storage()->storeForTask($this->managedTask($task), $this->managed($this->bob), 'direct.txt', 'direct');
        $foreign = $this->storage()->storeForDescription($this->managedTask($other), $this->managed($this->bob), 'other.png', self::PNG);
        $this->loginAs('alice@example.com');
        $referenced = $this->uploadTo($task, 'description', 'kept.png');
        $this->patch($task, ['description' => self::docWithImage('The error', $referenced)]);

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/attachments/discard', [
            'attachmentIds' => [$referenced, (int) $direct->getId(), (int) $foreign->getId(), 999999999],
        ]);

        self::assertResponseStatusCodeSame(204);
        self::assertTrue($this->rowExists($referenced));
        self::assertFileExists($this->pathOf($referenced));
        self::assertTrue($this->rowExists((int) $direct->getId()));
        self::assertTrue($this->rowExists((int) $foreign->getId()));
        self::assertFileExists($this->pathOf((int) $foreign->getId()));
    }

    public function testDiscardingRequiresAListOfIds(): void
    {
        $task = $this->persistTask();
        $this->loginAs('alice@example.com');
        $image = $this->uploadTo($task, 'description', 'screen.png');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/attachments/discard', ['attachmentIds' => 'all']);

        self::assertResponseStatusCodeSame(422);
        self::assertTrue($this->rowExists($image));
    }

    public function testDiscardingIsRefusedToAnonymousCallers(): void
    {
        $task = $this->persistTask();

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/attachments/discard', ['attachmentIds' => []]);

        self::assertResponseStatusCodeSame(401);
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string, mixed> */
    private static function doc(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    }

    /** @return array<string, mixed> */
    private static function docWithImage(string $text, int $attachmentId): array
    {
        return ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]],
            ['type' => 'image', 'attrs' => ['attachmentId' => $attachmentId, 'alt' => null, 'title' => null]],
        ]];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function patch(Task $task, array $payload): void
    {
        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), $payload);
        self::assertResponseStatusCodeSame(200);
    }

    /** Uploads a PNG as the editor does; returns the attachment id. */
    private function uploadTo(Task $task, string $context, string $name): int
    {
        $path = tempnam(sys_get_temp_dir(), 'kanbai-197-upload-');
        self::assertIsString($path);
        file_put_contents($path, self::PNG);
        $this->temporaryFiles[] = $path;

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/attachments', ['anonymized' => '1', 'context' => $context], ['file' => new UploadedFile($path, $name, null, null, true)]);
        self::assertResponseStatusCodeSame(201);
        $json = $this->responseJson();
        self::assertIsInt($json['id']);

        return $json['id'];
    }

    /** @return list<int> the ids listed in GET /api/tasks/{id} */
    private function listedAttachmentIds(Task $task): array
    {
        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);

        return array_map(static fn (array $attachment): int => $attachment['id'], $this->responseJson()['attachments']);
    }

    private function pathOf(int $attachmentId): string
    {
        $attachment = $this->entityManager()->find(Attachment::class, $attachmentId);
        self::assertNotNull($attachment);

        return $this->storage()->path($attachment);
    }

    private function rowExists(int $attachmentId): bool
    {
        return 1 === (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM attachment WHERE id = ?', [$attachmentId]);
    }

    private function countApprovals(Task $task): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM approval WHERE task_id = ?', [$task->getId()]);
    }

    /**
     * A task with a description and a DoD, whose type is associated with its team with the given
     * rule. Fixtures must be created before the first request (the kernel is rebooted between requests).
     *
     * @param list<Developer> $approvers
     */
    private function persistTask(int $requiredApprovals = 2, array $approvers = []): Task
    {
        $entityManager = $this->entityManager();
        $unique = $this->suffix.' '.bin2hex(random_bytes(3));
        $team = new Team('Task 197 team '.$unique);
        $type = new TaskType('Task 197 type '.$unique);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $project = new Project('Task 197 project '.$unique);
        $task = new Task('Fix the login page', $project, $team, $type, $this->managed($this->alice));
        $task->setDescription(self::doc('Old description'));
        $task->setDod(self::doc('Old DoD'));
        $task->setStoryPoints(3.0);
        foreach ([$team, $type, $association, $project, $task] as $entity) {
            $entityManager->persist($entity);
        }
        foreach ($approvers as $approver) {
            $task->approve($this->managed($approver));
        }
        $entityManager->flush();

        return $task;
    }

    private function managedTask(Task $task): Task
    {
        $managed = $this->entityManager()->find(Task::class, $task->getId());
        self::assertNotNull($managed);

        return $managed;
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

    private function managed(Developer $developer): Developer
    {
        if ($this->entityManager()->contains($developer)) {
            return $developer;
        }
        $managed = $this->entityManager()->find(Developer::class, $developer->getId());
        self::assertNotNull($managed);

        return $managed;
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
