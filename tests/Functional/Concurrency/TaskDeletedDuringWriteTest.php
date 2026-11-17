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
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Events;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * TASK 183: a task deleted while the request waits for its lock answers 404
 * {"error": "Task not found."}, never 500 (docs/api.md, "Conflicts and concurrent writes"):
 * attachments (add, delete, replace), approval, comment.
 *
 * Also: a task that keeps changing team concurrently during a team change or a backlog reordering
 * (more than the services' retries) answers 409 {"error", "code": "concurrent_modification"},
 * never 500.
 *
 * Concurrency simulated with ConcurrentCommit::afterLoad() (see there), and for the repeated team
 * changes with a listener firing on every load of a Team (the services lock team rows, then the
 * task row: the listener moves the task in between, at each attempt).
 */
final class TaskDeletedDuringWriteTest extends WebTestCase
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

    public function testAddingAnAttachmentToATaskDeletedMeanwhileAnswers404(): void
    {
        [$alice, $task] = $this->fixtures();
        $taskId = (int) $task->getId();
        $this->loginAs($alice);
        $race = $this->deleteAfterTaskRead($taskId);

        $this->client->request('POST', '/api/tasks/'.$taskId.'/attachments', ['anonymized' => '1'], ['file' => $this->upload('late', 'late.txt')]);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertTaskNotFound();
    }

    public function testDeletingAnAttachmentOfATaskDeletedMeanwhileAnswers404(): void
    {
        [$alice, $task] = $this->fixtures();
        $taskId = (int) $task->getId();
        $attachmentId = (int) $this->storage()->storeForTask($task, $alice, 'kept.txt', 'kept')->getId();
        $this->loginAs($alice);
        $race = $this->deleteAfterTaskRead($taskId);

        $this->client->request('DELETE', '/api/attachments/'.$attachmentId);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertTaskNotFound();
    }

    public function testReplacingAnAttachmentOfATaskDeletedMeanwhileAnswers404(): void
    {
        [$alice, $task] = $this->fixtures();
        $taskId = (int) $task->getId();
        $attachmentId = (int) $this->storage()->storeForTask($task, $alice, 'v1.txt', 'v1')->getId();
        $this->loginAs($alice);
        $race = $this->deleteAfterTaskRead($taskId);

        $this->client->request('POST', '/api/attachments/'.$attachmentId.'/replace', ['anonymized' => '1'], ['file' => $this->upload('v2', 'v2.txt')]);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertTaskNotFound();
    }

    public function testApprovingATaskDeletedMeanwhileAnswers404(): void
    {
        [, $task] = $this->fixtures();
        $taskId = (int) $task->getId();
        $this->loginAs($this->register('bob'));
        $race = $this->deleteAfterTaskRead($taskId);

        $this->client->jsonRequest('POST', '/api/tasks/'.$taskId.'/approval');

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertTaskNotFound();
    }

    public function testWithdrawingAnApprovalOfATaskDeletedMeanwhileAnswers404(): void
    {
        [, $task] = $this->fixtures();
        $taskId = (int) $task->getId();
        $this->loginAs($this->register('bob'));
        $race = $this->deleteAfterTaskRead($taskId);

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$taskId.'/approval');

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertTaskNotFound();
    }

    public function testCommentingATaskDeletedMeanwhileAnswers404(): void
    {
        [$alice, $task] = $this->fixtures();
        $taskId = (int) $task->getId();
        $this->loginAs($alice);
        $race = $this->deleteAfterTaskRead($taskId);

        $this->client->jsonRequest('POST', '/api/tasks/'.$taskId.'/comments', ['content' => [
            'type' => 'doc',
            'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Late comment']]]],
        ]]);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertTaskNotFound();
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM comment WHERE task_id = ?', [$taskId]));
    }

    public function testATaskThatKeepsChangingTeamDuringATeamChangeAnswers409(): void
    {
        [$alice, $task, , $type] = $this->fixtures();
        [$target, $second, $third] = $this->teams($type, 3);
        $taskId = (int) $task->getId();
        $this->loginAs($alice);
        $this->entityManager()->clear();
        $moves = $this->keepMovingTheTask($taskId, (int) $second->getId(), (int) $third->getId());

        $this->client->jsonRequest('POST', '/api/tasks/'.$taskId.'/team', ['teamId' => $target->getId()]);

        self::assertGreaterThanOrEqual(3, $moves->count, 'The task must change team at every attempt.');
        $this->assertConcurrentModification();
    }

    public function testATaskThatKeepsChangingTeamDuringABacklogReorderingAnswers409(): void
    {
        [$alice, $task, , $type] = $this->fixtures();
        [$second, $third] = $this->teams($type, 2);
        $taskId = (int) $task->getId();
        $this->loginAs($alice);
        $this->entityManager()->clear();
        $moves = $this->keepMovingTheTask($taskId, (int) $second->getId(), (int) $third->getId());

        $this->client->jsonRequest('PUT', '/api/tasks/'.$taskId.'/backlog-position', ['position' => 'top']);

        self::assertGreaterThanOrEqual(3, $moves->count, 'The task must change team at every attempt.');
        $this->assertConcurrentModification();
    }

    // ---------------------------------------------------------------- helpers

    private function deleteAfterTaskRead(int $taskId): ConcurrentCommit
    {
        $this->entityManager()->clear();

        return ConcurrentCommit::afterLoad($this->entityManager(), Task::class, $taskId, static function (Connection $connection) use ($taskId): void {
            $connection->executeStatement('DELETE FROM task WHERE id = ?', [$taskId]);
        });
    }

    /**
     * Every time a Team is loaded (the services lock the team rows before the task row), the task
     * moves to $first or $second, whichever differs from the team the request holds for it: each
     * attempt of the service sees the task in another team than the one it locked.
     */
    private function keepMovingTheTask(int $taskId, int $first, int $second): object
    {
        $em = $this->entityManager();
        $listener = new class($taskId, $first, $second) {
            public int $count = 0;

            public function __construct(private readonly int $taskId, private readonly int $first, private readonly int $second)
            {
            }

            public function postLoad(PostLoadEventArgs $args): void
            {
                if (!$args->getObject() instanceof Team) {
                    return;
                }
                $em = $args->getObjectManager();
                $task = $em->getUnitOfWork()->tryGetById($this->taskId, Task::class);
                $held = $task instanceof Task
                    ? (int) $task->getTeam()->getId()
                    : (int) $em->getConnection()->fetchOne('SELECT team_id FROM task WHERE id = ?', [$this->taskId]);
                $next = $held === $this->first ? $this->second : $this->first;
                $em->getConnection()->executeStatement('UPDATE task SET team_id = ? WHERE id = ?', [$next, $this->taskId]);
                ++$this->count;
            }
        };
        $em->getEventManager()->addEventListener([Events::postLoad], $listener);

        return $listener;
    }

    /**
     * A To do backlog task created by Alice, of a type associated with its team (no approval required).
     *
     * @return array{Developer, Task, Team, TaskType}
     */
    private function fixtures(): array
    {
        $alice = $this->register('alice');

        $em = $this->entityManager();
        $project = new Project('Task 183 project '.$this->suffix);
        $team = new Team('Task 183 team '.$this->suffix);
        $type = new TaskType('Task 183 type '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $task = new Task('Deletion race', $project, $team, $type, $alice);
        $task->setBacklogPosition(0);
        foreach ([$project, $team, $type, $association, $task] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        return [$alice, $task, $team, $type];
    }

    /**
     * @return list<Team> active teams associated with the type
     */
    private function teams(TaskType $type, int $count): array
    {
        $em = $this->entityManager();
        $teams = [];
        for ($i = 1; $i <= $count; ++$i) {
            $team = new Team('Task 183 team '.$i.' '.$this->suffix);
            $em->persist($team);
            $em->persist(new TeamTaskType($team, $type));
            $teams[] = $team;
        }
        $em->flush();

        return $teams;
    }

    private function register(string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($name.'-'.$this->suffix.'@example.com', ucfirst($name), self::PASSWORD);
    }

    private function loginAs(Developer $developer): void
    {
        $this->client->jsonRequest('POST', '/api/login', ['email' => $developer->getEmail(), 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
    }

    private function upload(string $content, string $originalName): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'kanbai-183-upload-');
        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, $originalName, null, null, true);
    }

    private function assertTaskNotFound(): void
    {
        self::assertResponseStatusCodeSame(404, (string) $this->client->getResponse()->getContent());
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['error' => 'Task not found.'], json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    private function assertConcurrentModification(): void
    {
        self::assertResponseStatusCodeSame(409, (string) $this->client->getResponse()->getContent());
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertIsString($json['error'] ?? null);
        self::assertSame('concurrent_modification', $json['code'] ?? null);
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
