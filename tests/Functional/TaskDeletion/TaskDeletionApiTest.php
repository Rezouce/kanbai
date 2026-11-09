<?php

namespace App\Tests\Functional\TaskDeletion;

use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Repository\SprintOccurrenceRepository;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Developer\DeveloperRegistration;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 034: DELETE /api/tasks/{id}, optional JSON body {"comment": string}. Any authenticated
 * developer (App\Service\Task\TaskDeletion behind it).
 *
 * - Done task (in the backlog or after a closed sprint) -> 409 {"error"}, never deleted.
 * - Task in an active sprint -> 409 {"error"}.
 * - Already archived task -> 409 {"error"} (an archived task cannot be restored: no restore route).
 * - Not Done, not in an active sprint, has participated in a sprint -> ARCHIVED, never physically
 *   deleted: "comment" mandatory (missing, null or blank -> 422 {"error"}, nothing changed);
 *   204 without body. The task stays consultable (GET /api/tasks/{id} -> 200), the comment and
 *   the actor are kept on the task (Task::getArchiveComment() / getArchivedBy()), sprint
 *   occurrences untouched.
 * - Never participated in a sprint -> PHYSICALLY deleted (204, then GET -> 404) with its comments,
 *   attachments (rows and files, comment attachments included), approvals, assignments and
 *   blockage history. A "comment" is accepted and ignored.
 * - Unknown task: 404 {"error"}. Anonymous: 401 JSON of the firewall.
 */
final class TaskDeletionApiTest extends WebTestCase
{
    use TestStorageDirectoryTrait;

    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;
    private Developer $alice;
    private Developer $bob;
    private Developer $carol;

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
        self::wipeStorageDirectory();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- access

    public function testAnonymousDeletionIsRejected(): void
    {
        $task = $this->persistTask();

        $this->client->request('DELETE', '/api/tasks/'.$task->getId());

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertTrue($this->taskExists($task->getId()));
    }

    public function testDeletingAnUnknownTaskReturns404(): void
    {
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('DELETE', '/api/tasks/999999999', ['comment' => 'Gone']);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
    }

    // ---------------------------------------------------------------- physical deletion

    public function testATaskThatNeverJoinedASprintIsPhysicallyDeletedWithEverythingAttached(): void
    {
        $task = $this->persistTask();
        $other = $this->persistTask();
        $entityManager = $this->entityManager();
        $task->approve($this->bob);
        $task->assign($this->carol);
        $task->block($this->bob, 'Waiting for the API');
        $entityManager->flush();
        $task->unblock($this->bob);
        $entityManager->flush();
        $comment = $this->persistComment($task, $this->carol);
        $otherComment = $this->persistComment($other, $this->carol);
        $storage = $this->storage();
        $paths = array_map($storage->path(...), [
            $storage->storeForTask($task, $this->bob, 'task.txt', 'task'),
            $storage->storeForDescription($task, $this->bob, 'description.txt', 'description'),
            $storage->storeForDod($task, $this->bob, 'dod.txt', 'dod'),
            $storage->storeForComment($comment, $this->carol, 'comment.txt', 'comment'),
        ]);
        $otherPath = $storage->path($storage->storeForComment($otherComment, $this->carol, 'other.txt', 'other'));
        $id = $task->getId();
        $commentId = $comment->getId();
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$id, ['confirmed' => true]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', (string) $this->client->getResponse()->getContent());
        self::assertFalse($this->taskExists($id));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM comment WHERE task_id = ? OR id = ?', $id, $commentId));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM attachment WHERE task_id = ? OR comment_id = ?', $id, $commentId));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM approval WHERE task_id = ?', $id));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM task_assignment WHERE task_id = ?', $id));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM blockage WHERE task_id = ?', $id));
        foreach ($paths as $path) {
            self::assertFileDoesNotExist($path);
        }

        self::assertTrue($this->taskExists($other->getId()));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM comment WHERE task_id = ?', $other->getId()));
        self::assertFileExists($otherPath);

        $this->client->request('GET', '/api/tasks/'.$id);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheCommentIsAcceptedAndIgnoredForAPhysicalDeletion(): void
    {
        $task = $this->persistTask();
        $this->setTaskStatus($task, 'in_progress');
        $this->loginAs('carol@example.com');

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$task->getId(), ['comment' => 'Duplicate', 'confirmed' => true]);

        self::assertResponseStatusCodeSame(204);
        self::assertFalse($this->taskExists($task->getId()));
    }

    // ---------------------------------------------------------------- archiving

    public function testATaskThatJoinedAClosedSprintIsArchivedAndStaysConsultable(): void
    {
        $task = $this->persistTask();
        $this->addToSprint($task, closed: true);
        $comment = $this->persistComment($task, $this->carol);
        $path = $this->storage()->path($this->storage()->storeForComment($comment, $this->carol, 'comment.txt', 'comment'));
        $id = $task->getId();
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$id, ['comment' => 'Abandoned after the review', 'confirmed' => true]);

        self::assertResponseStatusCodeSame(204);
        self::assertTrue($this->taskExists($id));
        self::assertNotNull($this->connection()->fetchOne('SELECT archived_at FROM task WHERE id = ?', [$id]));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM comment WHERE task_id = ?', $id));
        self::assertFileExists($path);

        $entityManager = $this->entityManager();
        $entityManager->clear();
        $archived = $entityManager->find(Task::class, $id);
        self::assertNotNull($archived);
        self::assertTrue($archived->isArchived());
        self::assertSame('Abandoned after the review', $archived->getArchiveComment());
        self::assertSame($this->bob->getId(), $archived->getArchivedBy()?->getId());
        /** @var SprintOccurrenceRepository $occurrences */
        $occurrences = static::getContainer()->get(SprintOccurrenceRepository::class);
        self::assertCount(1, $occurrences->findByTask($archived));

        $this->client->request('GET', '/api/tasks/'.$id);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($id, $this->responseJson()['id']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null}>
     */
    public static function missingComments(): iterable
    {
        yield 'no body' => [null];
        yield 'empty body' => [[]];
        yield 'null' => [['comment' => null]];
        yield 'empty' => [['comment' => '']];
        yield 'blank' => [['comment' => "  \n\t "]];
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('missingComments')]
    public function testArchivingRequiresAComment(?array $body): void
    {
        $task = $this->persistTask();
        $this->addToSprint($task, closed: true);
        $id = $task->getId();
        $this->loginAs('bob@example.com');

        if (null === $body) {
            $this->client->request('DELETE', '/api/tasks/'.$id);
        } else {
            $this->client->jsonRequest('DELETE', '/api/tasks/'.$id, $body);
        }

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        $this->assertNotArchived($id);
    }

    public function testAnArchivedTaskCannotBeDeletedAgain(): void
    {
        $task = $this->persistTask();
        $this->addToSprint($task, closed: true);
        $id = $task->getId();
        $this->loginAs('bob@example.com');
        $this->client->jsonRequest('DELETE', '/api/tasks/'.$id, ['comment' => 'First', 'confirmed' => true]);
        self::assertResponseStatusCodeSame(204);
        $archivedAt = $this->connection()->fetchOne('SELECT archived_at FROM task WHERE id = ?', [$id]);

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$id, ['comment' => 'Second']);

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertTrue($this->taskExists($id));
        self::assertSame($archivedAt, $this->connection()->fetchOne('SELECT archived_at FROM task WHERE id = ?', [$id]));
        $entityManager = $this->entityManager();
        $entityManager->clear();
        self::assertSame('First', $entityManager->find(Task::class, $id)?->getArchiveComment());
    }

    public function testAnArchivedTaskCannotBeRestored(): void
    {
        $task = $this->persistTask();
        $this->addToSprint($task, closed: true);
        $id = $task->getId();
        $this->loginAs('bob@example.com');
        $this->client->jsonRequest('DELETE', '/api/tasks/'.$id, ['comment' => 'Archived', 'confirmed' => true]);
        self::assertResponseStatusCodeSame(204);
        $archivedAt = $this->connection()->fetchOne('SELECT archived_at FROM task WHERE id = ?', [$id]);
        self::assertNotNull($archivedAt);

        foreach (['/restore', '/unarchive'] as $path) {
            $this->client->jsonRequest('POST', '/api/tasks/'.$id.$path);
            self::assertContains($this->client->getResponse()->getStatusCode(), [404, 405], 'POST '.$path);
        }
        $this->client->jsonRequest('PATCH', '/api/tasks/'.$id, ['archived' => false, 'archivedAt' => null]);

        self::assertSame($archivedAt, $this->connection()->fetchOne('SELECT archived_at FROM task WHERE id = ?', [$id]));
    }

    // ---------------------------------------------------------------- refusals

    /**
     * @return iterable<string, array{bool}>
     */
    public static function doneTasks(): iterable
    {
        yield 'in the backlog, never in a sprint' => [false];
        yield 'after a closed sprint' => [true];
    }

    #[DataProvider('doneTasks')]
    public function testADoneTaskIsNeverDeleted(bool $joinedASprint): void
    {
        $task = $this->persistTask();
        if ($joinedASprint) {
            $this->addToSprint($task, closed: true);
        }
        $this->setTaskStatus($task, 'done');
        $id = $task->getId();
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$id, ['comment' => 'Please delete']);

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        $this->assertNotArchived($id);
    }

    public function testATaskInAnActiveSprintCannotBeDeleted(): void
    {
        $task = $this->persistTask();
        $this->addToSprint($task, closed: false);
        $id = $task->getId();
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$id, ['comment' => 'Please delete']);

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        $this->assertNotArchived($id);
    }

    // ---------------------------------------------------------------- helpers

    private function assertNotArchived(int $id): void
    {
        self::assertTrue($this->taskExists($id));
        self::assertNull($this->connection()->fetchOne('SELECT archived_at FROM task WHERE id = ?', [$id]));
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
     * A "To do" task created by Alice, in its own project/team/type.
     * Fixtures must be created before the first request (the kernel is rebooted between requests).
     */
    private function persistTask(): Task
    {
        $entityManager = $this->entityManager();
        $unique = $this->suffix.' '.bin2hex(random_bytes(3));
        $project = new Project('Task 034 project '.$unique);
        $team = new Team('Task 034 team '.$unique);
        $type = new TaskType('Task 034 type '.$unique);
        $association = new TeamTaskType($team, $type);
        $task = new Task('Fix the login page', $project, $team, $type, $this->alice);
        foreach ([$project, $team, $type, $association, $task] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();

        return $task;
    }

    private function addToSprint(Task $task, bool $closed): void
    {
        $entityManager = $this->entityManager();
        $sprint = new Sprint($task->getTeam(), 1, 'Sprint 1 - '.$this->suffix, new \DateTimeImmutable('-2 weeks'));
        $occurrence = SprintOccurrence::planned($sprint, $task, null);
        if ($closed) {
            $occurrence->recordClosing($task->getStatus(), 0.0, null);
            $sprint->close(new \DateTimeImmutable('-1 day'));
        }
        $entityManager->persist($sprint);
        $entityManager->persist($occurrence);
        $entityManager->flush();
    }

    private function persistComment(Task $task, Developer $author): Comment
    {
        $comment = new Comment($task, $author, ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'A comment']]]]]);
        $this->entityManager()->persist($comment);
        $this->entityManager()->flush();

        return $comment;
    }

    /**
     * No transition API yet: the status is set in the database.
     */
    private function setTaskStatus(Task $task, string $status): void
    {
        $this->connection()->executeStatement('UPDATE task SET status = ? WHERE id = ?', [$status, $task->getId()]);
        $this->entityManager()->refresh($task);
    }

    private function taskExists(?int $id): bool
    {
        return 1 === $this->countRows('SELECT COUNT(*) FROM task WHERE id = ?', $id);
    }

    private function countRows(string $sql, int|string|null ...$parameters): int
    {
        return (int) $this->connection()->fetchOne($sql, array_values($parameters));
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
