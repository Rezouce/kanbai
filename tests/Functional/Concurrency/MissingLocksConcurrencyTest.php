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

/**
 * TASK 196: writes that used to read a row without a lock (or lock it through
 * EntityManager::refresh(), which fails with a 500 on a row deleted meanwhile).
 *
 * 1. A task deleted while the request waits for its lock answers 404 {"error": "Task not found."}:
 *    block, unblock, edit, delete, backlog reordering.
 * 2. A project deleted or archived (or a team deleted) concurrently with a task creation, or with a
 *    project change of a task, answers 422 and writes nothing.
 * 3. A description attachment deleted concurrently with an edit that references it: the edit is
 *    refused (422), the description is unchanged.
 *
 * Concurrency simulated with ConcurrentCommit (see there).
 */
final class MissingLocksConcurrencyTest extends WebTestCase
{
    use TestStorageDirectoryTrait;

    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->suffix = bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        self::wipeStorageDirectory();
        parent::tearDown();
    }

    // ------------------------------------------------- 1. task deleted meanwhile

    public function testBlockingATaskDeletedMeanwhileAnswers404(): void
    {
        [$alice, , , , $task] = $this->fixtures();
        $taskId = (int) $task->getId();
        $this->loginAs($alice);
        $race = $this->deleteTaskAfterRead($taskId);

        $this->client->jsonRequest('POST', '/api/tasks/'.$taskId.'/block', ['comment' => 'Waiting for the API']);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertTaskNotFound();
    }

    public function testUnblockingATaskDeletedMeanwhileAnswers404(): void
    {
        [$alice, , , , $task] = $this->fixtures();
        $taskId = (int) $task->getId();
        $this->loginAs($alice);
        $race = $this->deleteTaskAfterRead($taskId);

        $this->client->jsonRequest('POST', '/api/tasks/'.$taskId.'/unblock');

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertTaskNotFound();
    }

    public function testEditingATaskDeletedMeanwhileAnswers404(): void
    {
        [$alice, , , , $task] = $this->fixtures();
        $taskId = (int) $task->getId();
        $this->loginAs($alice);
        $race = $this->deleteTaskAfterRead($taskId);

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$taskId, ['title' => 'Late title']);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertTaskNotFound();
    }

    public function testDeletingATaskDeletedMeanwhileAnswers404(): void
    {
        [$alice, , , , $task] = $this->fixtures();
        $taskId = (int) $task->getId();
        $this->loginAs($alice);
        $race = $this->deleteTaskAfterRead($taskId);

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$taskId, ['confirmed' => true]);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertTaskNotFound();
    }

    public function testReorderingATaskDeletedMeanwhileAnswers404(): void
    {
        [$alice, , , , $task] = $this->fixtures();
        $taskId = (int) $task->getId();
        $this->loginAs($alice);
        $race = $this->deleteTaskAfterRead($taskId);

        $this->client->jsonRequest('PUT', '/api/tasks/'.$taskId.'/backlog-position', ['position' => 'top']);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertTaskNotFound();
    }

    // ------------------------------------- 2. project (or team) gone at creation

    public function testCreatingATaskInAProjectDeletedMeanwhileAnswers422AndCreatesNothing(): void
    {
        [$alice, $project, $team, $type] = $this->fixtures(withTask: false);
        $projectId = (int) $project->getId();
        $this->loginAs($alice);
        $race = $this->afterRead(Project::class, $projectId, 'DELETE FROM project WHERE id = ?');

        $this->createTask('Created in a deleted project', $team, $type, $projectId);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertCreationRefused('project', 'Created in a deleted project');
    }

    public function testCreatingATaskInAProjectArchivedMeanwhileAnswers422AndCreatesNothing(): void
    {
        [$alice, $project, $team, $type] = $this->fixtures(withTask: false);
        $projectId = (int) $project->getId();
        $this->loginAs($alice);
        $race = $this->afterRead(Project::class, $projectId, 'UPDATE project SET archived = true WHERE id = ?');

        $this->createTask('Created in an archived project', $team, $type, $projectId);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertCreationRefused('project', 'Created in an archived project');
    }

    public function testCreatingATaskInATeamDeletedMeanwhileAnswers422AndCreatesNothing(): void
    {
        [$alice, $project, $team, $type] = $this->fixtures(withTask: false);
        $teamId = (int) $team->getId();
        $this->loginAs($alice);
        // The (team, type) association goes with the team (ON DELETE CASCADE).
        $race = $this->afterRead(Team::class, $teamId, 'DELETE FROM team WHERE id = ?');

        $this->createTask('Created in a deleted team', $team, $type, (int) $project->getId());

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertCreationRefused('team', 'Created in a deleted team');
    }

    // ------------------------------------- 2. project gone at a project change

    public function testMovingATaskToAProjectDeletedMeanwhileAnswers422AndKeepsTheProject(): void
    {
        [$alice, $project, , , $task] = $this->fixtures();
        $target = $this->project('target');
        $taskId = (int) $task->getId();
        $targetId = (int) $target->getId();
        $this->loginAs($alice);
        $race = $this->afterRead(Project::class, $targetId, 'DELETE FROM project WHERE id = ?');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$taskId, ['projectId' => $targetId]);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        self::assertResponseStatusCodeSame(422, (string) $this->client->getResponse()->getContent());
        self::assertIsString($this->responseJson()['error'] ?? null);
        self::assertSame((int) $project->getId(), (int) $this->connection()->fetchOne('SELECT project_id FROM task WHERE id = ?', [$taskId]));
    }

    public function testMovingATaskToAProjectArchivedMeanwhileAnswers422AndKeepsTheProject(): void
    {
        [$alice, $project, , , $task] = $this->fixtures();
        $target = $this->project('target');
        $taskId = (int) $task->getId();
        $targetId = (int) $target->getId();
        $this->loginAs($alice);
        $race = $this->afterRead(Project::class, $targetId, 'UPDATE project SET archived = true WHERE id = ?');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$taskId, ['projectId' => $targetId]);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        self::assertResponseStatusCodeSame(422, (string) $this->client->getResponse()->getContent());
        self::assertIsString($this->responseJson()['error'] ?? null);
        self::assertSame((int) $project->getId(), (int) $this->connection()->fetchOne('SELECT project_id FROM task WHERE id = ?', [$taskId]));
    }

    // ---------------------------- 3. attachment deleted during an edit referencing it

    public function testAnEditReferencingAnAttachmentDeletedMeanwhileIsRefusedAndKeepsTheDescription(): void
    {
        [$alice, , , , $task] = $this->fixtures();
        $taskId = (int) $task->getId();
        $attachmentId = (int) $this->storage()->storeForDescription($task, $alice, 'diagram.txt', 'diagram')->getId();
        $this->loginAs($alice);
        $this->entityManager()->clear();
        // Another request deletes the attachment (not referenced yet, so allowed) after the
        // edit read the task, just before the edit gets the task lock.
        $race = ConcurrentCommit::afterLockedLoad($this->entityManager(), Task::class, $taskId, static function (Connection $connection) use ($attachmentId): void {
            $connection->executeStatement('DELETE FROM attachment WHERE id = ?', [$attachmentId]);
        });

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$taskId, ['description' => [
            'type' => 'doc',
            'content' => [['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'See '],
                ['type' => 'attachment', 'attrs' => ['attachmentId' => $attachmentId, 'name' => 'diagram.txt']],
            ]]],
        ]]);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        self::assertResponseStatusCodeSame(422, (string) $this->client->getResponse()->getContent());
        self::assertIsString($this->responseJson()['error'] ?? null);
        self::assertNull($this->connection()->fetchOne('SELECT description FROM task WHERE id = ?', [$taskId]));
    }

    // ---------------------------------------------------------------- helpers

    private function deleteTaskAfterRead(int $taskId): ConcurrentCommit
    {
        return $this->afterRead(Task::class, $taskId, 'DELETE FROM task WHERE id = ?');
    }

    /**
     * @param class-string $class
     */
    private function afterRead(string $class, int $id, string $sql): ConcurrentCommit
    {
        $this->entityManager()->clear();

        return ConcurrentCommit::afterLoad($this->entityManager(), $class, $id, static function (Connection $connection) use ($sql, $id): void {
            $connection->executeStatement($sql, [$id]);
        });
    }

    /**
     * Alice, an active project, a team, a type associated with the team (no approval required)
     * and, with $withTask, a To do backlog task of Alice in them.
     *
     * @return array{Developer, Project, Team, TaskType, Task|null}
     */
    private function fixtures(bool $withTask = true): array
    {
        $alice = $this->register('alice');

        $em = $this->entityManager();
        $project = new Project('Task 196 project '.$this->suffix);
        $team = new Team('Task 196 team '.$this->suffix);
        $type = new TaskType('Task 196 type '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $entities = [$project, $team, $type, $association];
        $task = null;
        if ($withTask) {
            $task = new Task('Race', $project, $team, $type, $alice);
            $task->setBacklogPosition(0);
            $entities[] = $task;
        }
        foreach ($entities as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        return [$alice, $project, $team, $type, $task];
    }

    private function project(string $name): Project
    {
        $project = new Project('Task 196 '.$name.' '.$this->suffix);
        $this->entityManager()->persist($project);
        $this->entityManager()->flush();

        return $project;
    }

    private function createTask(string $title, Team $team, TaskType $type, int $projectId): void
    {
        $this->client->jsonRequest('POST', '/api/tasks', [
            'title' => $title,
            'teamId' => $team->getId(),
            'typeId' => $type->getId(),
            'projectId' => $projectId,
        ]);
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

    private function assertTaskNotFound(): void
    {
        self::assertResponseStatusCodeSame(404, (string) $this->client->getResponse()->getContent());
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame('Task not found.', $this->responseJson()['error'] ?? null);
    }

    private function assertCreationRefused(string $field, string $title): void
    {
        self::assertResponseStatusCodeSame(422, (string) $this->client->getResponse()->getContent());
        $json = $this->responseJson();
        self::assertIsString($json['error'] ?? null);
        self::assertSame($field, $json['field'] ?? null);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM task WHERE title = ?', [$title]));
    }

    /**
     * @return array<string, mixed>
     */
    private function responseJson(): array
    {
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);

        return $json;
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
