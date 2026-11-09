<?php

namespace App\Tests\Functional\ArchivedTaskWrites;

use App\Domain\Task\TaskStatus;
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
 * TASK 118: an archived task is READ ONLY, except its comments (TASK 030: "à tout moment").
 *
 * On an archived task, the following answer 409 {"error": string, "code": "task_archived"} and
 * change nothing (task row, assignees, approvals, attachment rows and stored files):
 * - POST /api/tasks/{id}/assignees/me (assignment);
 * - DELETE /api/tasks/{id}/assignees/{developerId} (removal of an assignee, by himself or by another);
 * - POST /api/tasks/{id}/attachments (adding an attachment);
 * - DELETE /api/attachments/{id} (deleting an attachment of the task);
 * - POST /api/attachments/{id}/replace (replacing one: a deletion plus an addition).
 * The detail ("actions" of GET /api/tasks/{id}) mirrors the rule: "assign" is false.
 *
 * Still allowed on an archived task (non-regression): commenting (POST /api/tasks/{id}/comments,
 * 201) and adding an attachment to one's comment (POST /api/comments/{id}/attachments, 201).
 * A task that is not archived keeps the current behaviour (assignments 200, attachments 201/204/200).
 */
final class ArchivedTaskWritesApiTest extends WebTestCase
{
    use TestStorageDirectoryTrait;

    private const string PASSWORD = 'S3cret-password!';
    private const string CODE = 'task_archived';

    private KernelBrowser $client;
    private string $suffix;
    private Developer $alice;
    private Developer $bob;
    private Developer $carol;
    /** @var list<string> */
    private array $temporaryFiles = [];

    private Task $task;
    private Attachment $attachment;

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

    // ---------------------------------------------------------------- assignments

    public function testAssigningOneselfToAnArchivedTaskIsRefused(): void
    {
        $this->archivedTask();
        $before = $this->snapshot();
        $this->loginAs('carol@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$this->task->getId().'/assignees/me');

        $this->assertArchivedRefusal();
        self::assertSame($before, $this->snapshot());
        self::assertSame([$this->bob->getId()], $this->assigneeIds());
    }

    public function testRemovingAnotherAssigneeOfAnArchivedTaskIsRefused(): void
    {
        $this->archivedTask();
        $before = $this->snapshot();
        $this->loginAs('carol@example.com');

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$this->task->getId().'/assignees/'.$this->bob->getId());

        $this->assertArchivedRefusal();
        self::assertSame($before, $this->snapshot());
        self::assertSame([$this->bob->getId()], $this->assigneeIds());
    }

    public function testRemovingOneselfFromAnArchivedTaskIsRefused(): void
    {
        $this->archivedTask();
        $before = $this->snapshot();
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$this->task->getId().'/assignees/'.$this->bob->getId());

        $this->assertArchivedRefusal();
        self::assertSame($before, $this->snapshot());
        self::assertSame([$this->bob->getId()], $this->assigneeIds());
    }

    public function testTheDetailOfAnArchivedTaskDoesNotOfferTheAssignment(): void
    {
        $this->archivedTask();
        $this->loginAs('carol@example.com');

        $this->client->jsonRequest('GET', '/api/tasks/'.$this->task->getId());

        self::assertResponseIsSuccessful();
        self::assertFalse($this->responseJson()['actions']['assign'], 'An archived task cannot change assignees.');
    }

    // ---------------------------------------------------------------- attachments

    public function testAddingAnAttachmentToAnArchivedTaskIsRefused(): void
    {
        $this->archivedTask();
        $before = $this->snapshot();
        $files = $this->storedFiles();
        $this->loginAs('carol@example.com');

        $this->client->request('POST', '/api/tasks/'.$this->task->getId().'/attachments', ['anonymized' => '1'], ['file' => $this->upload('late', 'late.txt')]);

        $this->assertArchivedRefusal();
        self::assertSame($before, $this->snapshot());
        self::assertSame($files, $this->storedFiles());
    }

    public function testDeletingAnAttachmentOfAnArchivedTaskIsRefused(): void
    {
        $this->archivedTask();
        $before = $this->snapshot();
        $files = $this->storedFiles();
        $path = $this->storage()->path($this->attachment);
        $this->loginAs('bob@example.com');

        $this->client->request('DELETE', '/api/attachments/'.$this->attachment->getId());

        $this->assertArchivedRefusal();
        self::assertSame($before, $this->snapshot());
        self::assertFileExists($path);
        self::assertSame($files, $this->storedFiles());
    }

    public function testReplacingAnAttachmentOfAnArchivedTaskIsRefused(): void
    {
        $this->archivedTask();
        $before = $this->snapshot();
        $files = $this->storedFiles();
        $path = $this->storage()->path($this->attachment);
        $this->loginAs('bob@example.com');

        $this->client->request('POST', '/api/attachments/'.$this->attachment->getId().'/replace', ['anonymized' => '1'], ['file' => $this->upload('v2', 'v2.txt')]);

        $this->assertArchivedRefusal();
        self::assertSame($before, $this->snapshot());
        self::assertFileExists($path);
        self::assertSame($files, $this->storedFiles());
    }

    public function testTheArchivedAttachmentStaysDownloadable(): void
    {
        $this->archivedTask();
        $this->loginAs('carol@example.com');

        $this->client->request('GET', '/api/attachments/'.$this->attachment->getId());

        self::assertResponseIsSuccessful();
    }

    // ---------------------------------------------------------------- comments still allowed

    public function testCommentingAnArchivedTaskIsStillAllowed(): void
    {
        $this->archivedTask();
        $before = $this->snapshot();
        $this->loginAs('carol@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$this->task->getId().'/comments', ['content' => self::document('Why it was archived')]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(self::document('Why it was archived'), $this->responseJson()['content']);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM comment WHERE task_id = ?', [$this->task->getId()]));
        self::assertSame($before, $this->snapshot(), 'Commenting changes neither the task, its assignees, approvals nor attachments.');
    }

    public function testAddingAnAttachmentToOnesCommentOnAnArchivedTaskIsStillAllowed(): void
    {
        $this->archivedTask();
        $this->loginAs('carol@example.com');
        $this->client->jsonRequest('POST', '/api/tasks/'.$this->task->getId().'/comments', ['content' => self::document('Logs attached')]);
        self::assertResponseStatusCodeSame(201);
        $commentId = $this->responseJson()['id'];

        $this->client->request('POST', '/api/comments/'.$commentId.'/attachments', ['anonymized' => '1'], ['file' => $this->upload('logs', 'logs.txt')]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM attachment WHERE task_id = ? AND context = 'comment'", [$this->task->getId()]));
    }

    // ---------------------------------------------------------------- not archived (non-regression)

    public function testANonArchivedTaskStillAcceptsAssignmentsAndAttachments(): void
    {
        $this->archivedTask(archived: false);
        $id = $this->task->getId();
        $this->loginAs('carol@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$id.'/assignees/me');
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$this->bob->getId(), $this->carol->getId()], $this->assigneeIds());

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$id.'/assignees/'.$this->bob->getId());
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$this->carol->getId()], $this->assigneeIds());

        $this->client->request('POST', '/api/tasks/'.$id.'/attachments', ['anonymized' => '1'], ['file' => $this->upload('more', 'more.txt')]);
        self::assertResponseStatusCodeSame(201);

        $this->client->request('DELETE', '/api/attachments/'.$this->attachment->getId());
        self::assertResponseStatusCodeSame(204);
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM attachment WHERE id = ?', [$this->attachment->getId()]));
    }

    public function testAnUnknownTaskIsStillNotFound(): void
    {
        $this->loginAs('carol@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/999999999/assignees/me');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/api/tasks/999999999/attachments', ['anonymized' => '1'], ['file' => $this->upload('x', 'x.txt')]);
        self::assertResponseStatusCodeSame(404);
    }

    // ---------------------------------------------------------------- assertions

    private function assertArchivedRefusal(): void
    {
        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->responseJson();
        self::assertIsString($json['error'] ?? null);
        self::assertNotSame('', $json['error']);
        self::assertSame(self::CODE, $json['code'] ?? null);
    }

    /**
     * Everything a refused attempt must leave untouched, read from the database.
     *
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        $connection = $this->connection();
        $id = $this->task->getId();

        return [
            'task' => $connection->fetchAssociative('SELECT title, description, dod, story_points, status, project_id, team_id, type_id, backlog_position, archived_at, archive_comment, archived_by_id, updated_at FROM task WHERE id = ?', [$id]),
            'assignees' => $connection->fetchAllAssociative('SELECT * FROM task_assignment WHERE task_id = ? ORDER BY developer_id', [$id]),
            'approvals' => $connection->fetchAllAssociative('SELECT developer_id, approved_at FROM approval WHERE task_id = ? ORDER BY developer_id', [$id]),
            'attachments' => $connection->fetchAllAssociative('SELECT id, original_name, context, uploaded_by_id FROM attachment WHERE task_id = ? ORDER BY id', [$id]),
        ];
    }

    /**
     * @return list<int>
     */
    private function assigneeIds(): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT developer_id FROM task_assignment WHERE task_id = ? ORDER BY assigned_at, id', [$this->task->getId()]));
    }

    // ---------------------------------------------------------------- fixtures

    /**
     * A To do backlog task of Core (created by Alice, approved by Carol, assigned to Bob, one direct
     * attachment uploaded by Bob), archived by Alice unless $archived is false. Fixtures are created
     * before the first request (the kernel is rebooted between requests).
     */
    private function archivedTask(bool $archived = true): void
    {
        $em = $this->entityManager();
        $team = new Team('Core '.$this->suffix);
        $type = new TaskType('Feature '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(1);
        $association->changeStoryPointsRequired(false);
        $project = new Project('Project '.$this->suffix);
        foreach ([$team, $type, $association, $project] as $entity) {
            $em->persist($entity);
        }

        $task = new Task('Archived task', $project, $team, $type, $this->managedDeveloper($this->alice));
        $task->setBacklogPosition(0);
        $task->setStoryPoints(3.0);
        $task->setDescription(self::document('Original description'));
        $task->setDod(self::document('Original DoD'));
        $task->moveToStatus(TaskStatus::ToDo);
        $task->approve($this->managedDeveloper($this->carol));
        $em->persist($task);
        $em->flush();
        $task->assign($this->managedDeveloper($this->bob));
        $em->flush();
        $this->task = $task;

        $this->attachment = $this->storage()->storeForTask($this->managedTask($task), $this->managedDeveloper($this->bob), 'evidence.txt', 'evidence');

        if ($archived) {
            $this->managedTask($task)->archive($this->managedDeveloper($this->alice), 'Obsolete');
            $em->flush();
        }
        $em->clear();
    }

    private function managedTask(Task $task): Task
    {
        $managed = $this->entityManager()->find(Task::class, $task->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function managedDeveloper(Developer $developer): Developer
    {
        $managed = $this->entityManager()->find(Developer::class, $developer->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function upload(string $content, string $originalName): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'kanbai-118-upload-');
        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, $originalName, null, null, true);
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
        sort($files);

        return $files;
    }

    private function storage(): AttachmentStorage
    {
        return static::getContainer()->get(AttachmentStorage::class);
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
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
