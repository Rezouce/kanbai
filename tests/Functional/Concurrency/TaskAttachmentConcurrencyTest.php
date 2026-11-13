<?php

namespace App\Tests\Functional\Concurrency;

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
 * TASK 154: writes of direct attachments (add, delete, replace) against concurrent changes of the task.
 *
 * Concurrency simulated with ConcurrentCommit::afterLoad(): the "other request" commits its change
 * right after the request under test read the task, before the service takes its locks. The
 * service must check the rules again under its locks (team row, then task row), on committed data.
 *
 * Expected behaviour:
 * - A sprint started with the task after the request read it: adding an attachment is refused,
 *   409 {"error"}, nothing stored.
 * - A task archived after the request read it: adding, deleting and replacing are refused,
 *   409 {"error"}, nothing changes (rows of the attachments).
 */
final class TaskAttachmentConcurrencyTest extends WebTestCase
{
    use TestStorageDirectoryTrait;

    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Same kernel and EntityManager for every request: the listeners of the test stay registered.
        $this->client->disableReboot();
        $this->suffix = bin2hex(random_bytes(4));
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

    public function testAnAttachmentCannotBeAddedOnceASprintStartedWithTheTaskAfterItWasRead(): void
    {
        [$alice, $task, $team, $type] = $this->fixtures();
        $taskId = (int) $task->getId();
        $teamId = (int) $team->getId();
        $typeId = (int) $type->getId();
        $this->loginAs($alice);
        $this->entityManager()->clear();
        $race = ConcurrentCommit::afterLoad($this->entityManager(), Task::class, $taskId, static function (Connection $connection) use ($teamId, $taskId, $typeId): void {
            $sprintId = (int) $connection->fetchOne("INSERT INTO sprint (number, name, started_at, team_id) VALUES (1, 'Sprint 1 - concurrent', NOW(), ?) RETURNING id", [$teamId]);
            $connection->executeStatement(
                "INSERT INTO sprint_occurrence (added_after_start, added_at, status_at_start, expected_status, sprint_id, task_id, type_at_entry_id) VALUES (false, NOW(), 'todo', 'done', ?, ?, ?)",
                [$sprintId, $taskId, $typeId],
            );
        });

        $this->client->request('POST', '/api/tasks/'.$taskId.'/attachments', ['anonymized' => '1'], ['file' => $this->upload('late', 'late.txt')]);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(409);
        self::assertSame(0, $this->attachmentCount($taskId));
    }

    public function testAnAttachmentCannotBeAddedToATaskArchivedAfterItWasRead(): void
    {
        [$alice, $task] = $this->fixtures();
        $taskId = (int) $task->getId();
        $this->loginAs($alice);
        $race = $this->archiveAfterTaskRead($taskId);

        $this->client->request('POST', '/api/tasks/'.$taskId.'/attachments', ['anonymized' => '1'], ['file' => $this->upload('late', 'late.txt')]);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(409);
        self::assertSame(0, $this->attachmentCount($taskId));
    }

    public function testAnAttachmentOfATaskArchivedAfterItWasReadCannotBeDeleted(): void
    {
        [$alice, $task] = $this->fixtures();
        $taskId = (int) $task->getId();
        $attachmentId = (int) $this->storage()->storeForTask($task, $alice, 'kept.txt', 'kept')->getId();
        $this->loginAs($alice);
        $race = $this->archiveAfterTaskRead($taskId);

        $this->client->request('DELETE', '/api/attachments/'.$attachmentId);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(409);
        self::assertSame([$attachmentId], $this->attachmentIds($taskId));
    }

    public function testAnAttachmentOfATaskArchivedAfterItWasReadCannotBeReplaced(): void
    {
        [$alice, $task] = $this->fixtures();
        $taskId = (int) $task->getId();
        $attachmentId = (int) $this->storage()->storeForTask($task, $alice, 'v1.txt', 'v1')->getId();
        $this->loginAs($alice);
        $race = $this->archiveAfterTaskRead($taskId);

        $this->client->request('POST', '/api/attachments/'.$attachmentId.'/replace', ['anonymized' => '1'], ['file' => $this->upload('v2', 'v2.txt')]);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(409);
        self::assertSame([$attachmentId], $this->attachmentIds($taskId));
    }

    // ---------------------------------------------------------------- helpers

    private function archiveAfterTaskRead(int $taskId): ConcurrentCommit
    {
        $this->entityManager()->clear();

        return ConcurrentCommit::afterLoad($this->entityManager(), Task::class, $taskId, static function (Connection $connection) use ($taskId): void {
            $connection->executeStatement('UPDATE task SET archived_at = NOW() WHERE id = ?', [$taskId]);
        });
    }

    /**
     * A To do backlog task created by Alice, of a type associated with its team (no approval required).
     *
     * @return array{Developer, Task, Team, TaskType}
     */
    private function fixtures(): array
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);
        $alice = $registration->register('alice-'.$this->suffix.'@example.com', 'Alice', self::PASSWORD);

        $em = $this->entityManager();
        $project = new Project('Task 154 project '.$this->suffix);
        $team = new Team('Task 154 team '.$this->suffix);
        $type = new TaskType('Task 154 type '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $task = new Task('Attachment race', $project, $team, $type, $alice);
        $task->setBacklogPosition(0);
        foreach ([$project, $team, $type, $association, $task] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        return [$alice, $task, $team, $type];
    }

    private function loginAs(Developer $developer): void
    {
        $this->client->jsonRequest('POST', '/api/login', ['email' => $developer->getEmail(), 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
    }

    private function upload(string $content, string $originalName): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'kanbai-154-upload-');
        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, $originalName, null, null, true);
    }

    private function assertExplicitError(int $status): void
    {
        self::assertResponseStatusCodeSame($status, (string) $this->client->getResponse()->getContent());
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertIsString($json['error'] ?? null);
        self::assertNotSame('', trim($json['error']));
    }

    private function attachmentCount(int $taskId): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM attachment WHERE task_id = ?', [$taskId]);
    }

    /**
     * @return list<int>
     */
    private function attachmentIds(int $taskId): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM attachment WHERE task_id = ? ORDER BY id', [$taskId]));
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
}
