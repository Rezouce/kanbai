<?php

namespace App\Tests\Functional\BlockedTaskRestrictions;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * TASK 043: restrictions of a blocked task through the API.
 *
 * While a task is blocked, among the status and assignment actions only the unblocking is allowed:
 * - PUT /api/tasks/{id}/status -> 409 {"error"} (TASK 040), nothing changes;
 * - POST /api/tasks/{id}/assignees/me and DELETE /api/tasks/{id}/assignees/{developerId} -> 409
 *   {"error"} when they would ACTUALLY change the assignees, nothing changes. A request without
 *   actual change (already assigned, not assigned) stays a 200 no-op, like the active sprint lock
 *   of TASK 031;
 * - POST /api/tasks/{id}/unblock (TASK 042) stays possible, its assignment choices included.
 * Comments and attachments added through a comment stay allowed. Title, description, DoD and the
 * other data follow the sprint rules only (locked in an active sprint, 409; editable otherwise).
 * The blocking survives the closing of the sprint, and the restrictions apply in the backlog and
 * in the next sprints until the task is unblocked.
 *
 * Blocked tasks and sprints are built through the entities (Task::block(), Sprint::close()).
 */
final class BlockedTaskRestrictionsApiTest extends WebTestCase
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

    // ---------------------------------------------------------------- status

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function statusChanges(): iterable
    {
        yield 'To do to In progress' => ['todo', 'in_progress'];
        yield 'In progress to To do' => ['in_progress', 'todo'];
        yield 'In progress to Done' => ['in_progress', 'done'];
    }

    #[DataProvider('statusChanges')]
    public function testTheStatusOfABlockedTaskCannotChange(string $from, string $to): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistBlockedTask($alice, $from, ['active'], [$alice]);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PUT', '/api/tasks/'.$task->getId().'/status', ['status' => $to]);

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame($from, $this->storedStatus($task));
        self::assertTrue($this->show($task)['blocked']);
    }

    // ---------------------------------------------------------------- assignees

    public function testAssigningOneselfToABlockedTaskIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistBlockedTask($alice, 'in_progress', ['active'], [$alice]);
        $this->loginAs('bob@example.com');

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/assignees/me');

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([$alice->getId()], $this->storedAssigneeIds($task));
    }

    public function testAssigningOneselfToABlockedTaskWithoutAssigneeIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistBlockedTask($alice, 'todo', ['active']);
        $this->loginAs('alice@example.com');

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/assignees/me');

        self::assertResponseStatusCodeSame(409);
        self::assertSame([], $this->storedAssigneeIds($task));
    }

    #[DataProvider('unassignedDevelopers')]
    public function testRemovingAnAssigneeOfABlockedTaskIsRefused(string $caller): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistBlockedTask($alice, 'in_progress', ['active'], [$alice, $bob]);
        $this->loginAs($caller);

        $this->client->request('DELETE', '/api/tasks/'.$task->getId().'/assignees/'.$alice->getId());

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([$alice->getId(), $bob->getId()], $this->storedAssigneeIds($task));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unassignedDevelopers(): iterable
    {
        yield 'the assignee himself' => ['alice@example.com'];
        yield 'another assignee' => ['bob@example.com'];
    }

    public function testAssignmentRequestsWithoutActualChangeStayNoOps(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistBlockedTask($alice, 'in_progress', ['active'], [$alice]);
        $this->loginAs('alice@example.com');

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/assignees/me');
        self::assertResponseStatusCodeSame(200);
        $this->client->request('DELETE', '/api/tasks/'.$task->getId().'/assignees/'.$bob->getId());
        self::assertResponseStatusCodeSame(200);

        self::assertSame([$alice->getId()], $this->storedAssigneeIds($task));
        self::assertTrue($this->show($task)['blocked']);
    }

    // ---------------------------------------------------------------- unblocking

    public function testAnAssigneeCanStillUnblock(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistBlockedTask($alice, 'in_progress', ['active'], [$alice]);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/unblock', []);

        self::assertResponseStatusCodeSame(200);
        self::assertFalse($this->responseJson()['blocked']);
        self::assertSame('in_progress', $this->storedStatus($task));
    }

    public function testANonAssigneeCanStillAssignHimselfToUnblock(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistBlockedTask($alice, 'in_progress', ['active'], [$alice]);
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/unblock', ['assignment' => 'self']);

        self::assertResponseStatusCodeSame(200);
        self::assertFalse($this->responseJson()['blocked']);
        self::assertSame([$alice->getId(), $bob->getId()], $this->storedAssigneeIds($task));
    }

    public function testStatusAndAssigneesCanChangeAgainOnceUnblocked(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistBlockedTask($alice, 'in_progress', ['active'], [$alice]);
        $managed = $this->managedTask($task);
        $managed->unblock($this->managed($alice));
        $this->entityManager()->flush();
        $this->loginAs('bob@example.com');

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/assignees/me');
        self::assertResponseStatusCodeSame(200);
        $this->client->request('DELETE', '/api/tasks/'.$task->getId().'/assignees/'.$alice->getId());
        self::assertResponseStatusCodeSame(200);
        $this->client->jsonRequest('PUT', '/api/tasks/'.$task->getId().'/status', ['status' => 'done']);
        self::assertResponseStatusCodeSame(200);

        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
        self::assertSame('done', $this->storedStatus($task));
    }

    // ---------------------------------------------------------------- comments and attachments

    public function testABlockedTaskCanBeCommentedWithAnAttachment(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistBlockedTask($alice, 'in_progress', ['active'], [$alice]);
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/comments', ['content' => self::doc('Any news?')]);
        self::assertResponseStatusCodeSame(201);
        $comment = $this->responseJson();

        $this->client->request('POST', '/api/comments/'.$comment['id'].'/attachments', ['anonymized' => '1'], ['file' => $this->uploadedFile('logs.txt', 'some logs')]);
        self::assertResponseStatusCodeSame(201);

        $this->client->request('GET', '/api/tasks/'.$task->getId().'/comments');
        self::assertResponseStatusCodeSame(200);
        $comments = $this->responseJson();
        self::assertCount(1, $comments);
        self::assertCount(1, $comments[0]['attachments']);
        self::assertTrue($this->show($task)['blocked']);
    }

    // ---------------------------------------------------------------- other data: sprint rules only

    public function testTheOtherDataOfABlockedTaskStayLockedInAnActiveSprint(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistBlockedTask($alice, 'in_progress', ['active'], [$alice]);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Renamed']);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('Blocked task', $this->storedTitle($task));
    }

    public function testTheOtherDataOfABlockedTaskAreEditableOutsideAnActiveSprint(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistBlockedTask($alice, 'in_progress', ['active'], [$alice]);
        $this->closeSprints($task);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Renamed', 'dod' => self::doc('Done when merged')]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Renamed', $this->storedTitle($task));
        self::assertTrue($this->responseJson()['blocked']);
    }

    // ---------------------------------------------------------------- persistence of the blocking

    public function testTheBlockingAndItsRestrictionsSurviveTheClosingOfTheSprint(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistBlockedTask($alice, 'in_progress', ['active'], [$alice]);
        $this->closeSprints($task);
        $this->loginAs('bob@example.com');

        self::assertTrue($this->show($task)['blocked']);
        self::assertSame(1, $this->activeBlockageCount($task));
        $this->assertStatusAndAssigneesAreLocked($task, [$alice->getId()]);
    }

    public function testTheRestrictionsApplyInTheNextSprintUntilTheUnblocking(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistBlockedTask($alice, 'in_progress', ['closed', 'active'], [$alice]);
        $this->loginAs('bob@example.com');

        self::assertTrue($this->show($task)['blocked']);
        $this->assertStatusAndAssigneesAreLocked($task, [$alice->getId()]);
    }

    public function testTheRestrictionsApplyToABlockedTaskThatNeverLeftTheBacklog(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistBlockedTask($alice, 'todo', [], [$alice]);
        $this->loginAs('bob@example.com');

        $this->assertStatusAndAssigneesAreLocked($task, [$alice->getId()]);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param list<int|null> $assigneeIds
     */
    private function assertStatusAndAssigneesAreLocked(Task $task, array $assigneeIds): void
    {
        $status = $this->storedStatus($task);
        $target = 'todo' === $status ? 'in_progress' : 'todo';

        $this->client->jsonRequest('PUT', '/api/tasks/'.$task->getId().'/status', ['status' => $target]);
        self::assertResponseStatusCodeSame(409);
        $this->client->request('POST', '/api/tasks/'.$task->getId().'/assignees/me');
        self::assertResponseStatusCodeSame(409);
        $this->client->request('DELETE', '/api/tasks/'.$task->getId().'/assignees/'.$assigneeIds[0]);
        self::assertResponseStatusCodeSame(409);

        self::assertSame($status, $this->storedStatus($task));
        self::assertSame($assigneeIds, $this->storedAssigneeIds($task));
    }

    /**
     * A task of $creator in a new team, type (associated) and project, assigned to $assignees in
     * that order. $sprints are created in order ('active' or 'closed', the task planned in each);
     * the task is blocked once planned (blocking needs an active sprint for the API, not for the
     * entity). The status is written directly in the table.
     *
     * @param list<string>    $sprints
     * @param list<Developer> $assignees
     */
    private function persistBlockedTask(Developer $creator, string $status, array $sprints, array $assignees = []): Task
    {
        $em = $this->entityManager();
        $team = new Team('Core '.$this->suffix);
        $type = new TaskType('Feature '.$this->suffix);
        $project = new Project('Blocked '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $task = new Task('Blocked task', $project, $team, $type, $this->managed($creator));
        foreach ([$team, $type, $project, $association, $task] as $entity) {
            $em->persist($entity);
        }
        foreach ($assignees as $assignee) {
            $task->assign($this->managed($assignee));
        }
        $em->flush();

        $task->block($this->managed($creator), 'Waiting for the API');
        $em->flush();

        foreach ($sprints as $index => $state) {
            $sprint = new Sprint($team, $index + 1, 'Sprint '.($index + 1));
            $em->persist($sprint);
            $em->persist(SprintOccurrence::planned($sprint, $task, null));
            $em->flush();
            if ('closed' === $state) {
                $sprint->close();
                $em->flush();
            }
        }

        $this->connection()->update('task', ['status' => $status], ['id' => $task->getId()]);
        $em->refresh($task);

        return $task;
    }

    private function closeSprints(Task $task): void
    {
        $em = $this->entityManager();
        $sprints = $em->getRepository(Sprint::class)->findBy(['team' => $this->managedTask($task)->getTeam()]);
        foreach ($sprints as $sprint) {
            if ($sprint->isActive()) {
                $sprint->close();
            }
        }
        $em->flush();
    }

    private function managedTask(Task $task): Task
    {
        $managed = $this->entityManager()->find(Task::class, $task->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    /**
     * @return array<string, mixed>
     */
    private function show(Task $task): array
    {
        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);

        return $this->responseJson();
    }

    private function storedStatus(Task $task): string
    {
        return (string) $this->connection()->fetchOne('SELECT status FROM task WHERE id = ?', [$task->getId()]);
    }

    private function storedTitle(Task $task): string
    {
        return (string) $this->connection()->fetchOne('SELECT title FROM task WHERE id = ?', [$task->getId()]);
    }

    private function activeBlockageCount(Task $task): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM blockage WHERE task_id = ? AND unblocked_at IS NULL', [$task->getId()]);
    }

    /**
     * @return list<int>
     */
    private function storedAssigneeIds(Task $task): array
    {
        return array_map('intval', $this->connection()->fetchFirstColumn(
            'SELECT developer_id FROM task_assignment WHERE task_id = ? ORDER BY assigned_at, id',
            [$task->getId()],
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private static function doc(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    }

    private function uploadedFile(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'kanbai-upload-');
        self::assertNotFalse($path);
        file_put_contents($path, $content);
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, $name, null, null, true);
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
