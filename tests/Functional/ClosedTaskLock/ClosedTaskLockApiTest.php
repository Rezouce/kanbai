<?php

namespace App\Tests\Functional\ClosedTaskLock;

use App\Domain\Task\TaskStatus;
use App\Entity\Attachment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Sprint\SprintClosing;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * TASK 117: a Done task that has taken part in a closed sprint is frozen (rule
 * App\Domain\Task\ClosedTaskLockRule, see tests/Unit/Task/ClosedTaskLockRuleTest).
 *
 * "Frozen" = Done AND has taken part in at least one closed sprint AND not in an active sprint.
 * Every ACTUAL change of the following answers 409 {"error": string, "code":
 * "task_locked_after_closing"} and changes nothing (task row, approvals, attachments and files,
 * sprint and occurrence rows, GET /api/sprints/{id}):
 * - PATCH /api/tasks/{id}: title, description, DoD, story points, project, type;
 * - POST /api/tasks/{id}/team;
 * - POST /api/tasks/{id}/attachments, DELETE /api/attachments/{id}, POST /api/attachments/{id}/replace;
 * - POST and DELETE /api/tasks/{id}/approval (always refused, even an approval already given or a
 *   withdrawal without approval: approvals of a closed task are history).
 * A PATCH without actual change stays a no-op (200), like the active sprint lock (TASK 031).
 *
 * Still allowed on the frozen task: comments (POST /api/tasks/{id}/comments) and assignments
 * (POST /api/tasks/{id}/assignees/me, DELETE /api/tasks/{id}/assignees/{developerId}).
 * Not frozen (non-regression): a non Done task back in the backlog after a closed sprint, a Done
 * task that never took part in a closed sprint, a Done task in an active sprint (active sprint
 * rules unchanged: approvals allowed, edits 409 without the closing code).
 */
final class ClosedTaskLockApiTest extends WebTestCase
{
    use TestStorageDirectoryTrait;

    private const string PASSWORD = 'S3cret-password!';
    private const string CODE = 'task_locked_after_closing';

    private KernelBrowser $client;
    private string $suffix;
    private Developer $alice;
    private Developer $bob;
    private Developer $carol;
    /** @var list<string> */
    private array $temporaryFiles = [];

    // Fixture of the frozen task.
    private Team $core;
    private Team $platform;
    private TaskType $feature;
    private TaskType $bug;
    private Task $task;
    private Sprint $sprint;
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

    // ---------------------------------------------------------------- PATCH /api/tasks/{id}

    /**
     * @return iterable<string, array{string}>
     */
    public static function frozenFields(): iterable
    {
        yield 'title' => ['title'];
        yield 'description' => ['description'];
        yield 'dod' => ['dod'];
        yield 'story points' => ['storyPoints'];
        yield 'type' => ['typeId'];
        yield 'project' => ['projectId'];
    }

    #[DataProvider('frozenFields')]
    public function testEditingAFrozenFieldIsRefused(string $field): void
    {
        $this->frozenTask();
        $before = $this->snapshot();
        $payload = match ($field) {
            'title' => ['title' => 'Renamed after closing'],
            'description' => ['description' => self::document('New description')],
            'dod' => ['dod' => self::document('New DoD')],
            'storyPoints' => ['storyPoints' => 8],
            'typeId' => ['typeId' => $this->bug->getId()],
            'projectId' => ['projectId' => $this->persistProject()->getId()],
        };
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$this->task->getId(), $payload);

        $this->assertLockedAfterClosing();
        self::assertSame($before, $this->snapshot());
    }

    public function testPatchingTheTitleIsRefusedAndTheClosedSprintIsUnchanged(): void
    {
        $this->frozenTask();
        $this->loginAs('alice@example.com');
        $sprintBefore = $this->closedSprintJson();

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$this->task->getId(), ['title' => 'Renamed after closing']);

        $this->assertLockedAfterClosing();
        self::assertSame('Frozen task', $this->connection()->fetchOne('SELECT title FROM task WHERE id = ?', [$this->task->getId()]));
        self::assertSame($sprintBefore, $this->closedSprintJson());
    }

    public function testAPatchWithoutActualChangeStaysANoOp(): void
    {
        $this->frozenTask();
        $before = $this->snapshot();
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$this->task->getId(), ['title' => 'Frozen task']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($before, $this->snapshot());
    }

    // ---------------------------------------------------------------- POST /api/tasks/{id}/team

    public function testChangingTheTeamIsRefused(): void
    {
        $this->frozenTask();
        $before = $this->snapshot();
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$this->task->getId().'/team', ['teamId' => $this->platform->getId()]);

        $this->assertLockedAfterClosing();
        self::assertSame($before, $this->snapshot());
    }

    // ---------------------------------------------------------------- attachments

    public function testAddingAnAttachmentIsRefused(): void
    {
        $this->frozenTask();
        $before = $this->snapshot();
        $files = $this->storedFiles();
        $this->loginAs('bob@example.com');

        $this->client->request('POST', '/api/tasks/'.$this->task->getId().'/attachments', ['anonymized' => '1'], ['file' => $this->upload('late', 'late.txt')]);

        $this->assertLockedAfterClosing();
        self::assertSame($before, $this->snapshot());
        self::assertSame($files, $this->storedFiles());
    }

    public function testDeletingAnAttachmentIsRefused(): void
    {
        $this->frozenTask();
        $before = $this->snapshot();
        $path = $this->storage()->path($this->attachment);
        $this->loginAs('bob@example.com');

        $this->client->request('DELETE', '/api/attachments/'.$this->attachment->getId());

        $this->assertLockedAfterClosing();
        self::assertSame($before, $this->snapshot());
        self::assertFileExists($path);
    }

    public function testReplacingAnAttachmentIsRefused(): void
    {
        $this->frozenTask();
        $before = $this->snapshot();
        $path = $this->storage()->path($this->attachment);
        $this->loginAs('bob@example.com');

        $this->client->request('POST', '/api/attachments/'.$this->attachment->getId().'/replace', ['anonymized' => '1'], ['file' => $this->upload('v2', 'v2.txt')]);

        $this->assertLockedAfterClosing();
        self::assertSame($before, $this->snapshot());
        self::assertFileExists($path);
    }

    // ---------------------------------------------------------------- approvals

    public function testApprovingIsRefused(): void
    {
        $this->frozenTask();
        $before = $this->snapshot();
        $this->loginAs('carol@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$this->task->getId().'/approval');

        $this->assertLockedAfterClosing();
        self::assertSame($before, $this->snapshot());
        self::assertSame([$this->bob->getId()], $this->approverIds());
    }

    public function testWithdrawingAnApprovalIsRefused(): void
    {
        $this->frozenTask();
        $before = $this->snapshot();
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$this->task->getId().'/approval');

        $this->assertLockedAfterClosing();
        self::assertSame($before, $this->snapshot());
        self::assertSame([$this->bob->getId()], $this->approverIds());
    }

    public function testEveryRefusedAttemptLeavesTheClosedSprintUnchanged(): void
    {
        $this->frozenTask();
        $this->loginAs('bob@example.com');
        $sprintBefore = $this->closedSprintJson();
        $before = $this->snapshot();
        $id = $this->task->getId();

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$id, ['title' => 'Renamed', 'storyPoints' => 13, 'typeId' => $this->bug->getId()]);
        $this->assertLockedAfterClosing();
        $this->client->jsonRequest('POST', '/api/tasks/'.$id.'/team', ['teamId' => $this->platform->getId()]);
        $this->assertLockedAfterClosing();
        $this->client->request('POST', '/api/tasks/'.$id.'/attachments', ['anonymized' => '1'], ['file' => $this->upload('late', 'late.txt')]);
        $this->assertLockedAfterClosing();
        $this->client->request('DELETE', '/api/attachments/'.$this->attachment->getId());
        $this->assertLockedAfterClosing();
        $this->client->jsonRequest('DELETE', '/api/tasks/'.$id.'/approval');
        $this->assertLockedAfterClosing();

        self::assertSame($before, $this->snapshot());
        self::assertSame($sprintBefore, $this->closedSprintJson());
    }

    // ---------------------------------------------------------------- still allowed

    public function testCommentingTheFrozenTaskIsAllowed(): void
    {
        $this->frozenTask();
        $before = $this->snapshot();
        $this->loginAs('carol@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$this->task->getId().'/comments', ['content' => self::document('Post-mortem note')]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM comment WHERE task_id = ?', [$this->task->getId()]));
        self::assertSame($before, $this->snapshot());
    }

    public function testAssigningAndUnassigningTheFrozenTaskIsAllowed(): void
    {
        $this->frozenTask();
        $this->loginAs('carol@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$this->task->getId().'/assignees/me');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([$this->carol->getId()], $this->assigneeIds());

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$this->task->getId().'/assignees/'.$this->carol->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->assigneeIds());
    }

    // ---------------------------------------------------------------- not frozen (non-regression)

    public function testANotDoneTaskBackFromAClosedSprintStaysEditable(): void
    {
        $this->frozenTask(TaskStatus::InProgress);
        $this->loginAs('alice@example.com');
        $sprintBefore = $this->closedSprintJson();
        $id = $this->task->getId();

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$id, ['title' => 'Renamed in the backlog']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('Renamed in the backlog', $this->connection()->fetchOne('SELECT title FROM task WHERE id = ?', [$id]));

        $this->client->request('POST', '/api/tasks/'.$id.'/attachments', ['anonymized' => '1'], ['file' => $this->upload('more', 'more.txt')]);
        self::assertResponseStatusCodeSame(201);

        $this->loginAs('carol@example.com');
        $this->client->jsonRequest('POST', '/api/tasks/'.$id.'/approval');
        self::assertResponseIsSuccessful();
        self::assertContains($this->carol->getId(), $this->approverIds());

        $this->client->jsonRequest('POST', '/api/tasks/'.$id.'/team', ['teamId' => $this->platform->getId()]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($this->platform->getId(), (int) $this->connection()->fetchOne('SELECT team_id FROM task WHERE id = ?', [$id]));

        // The participation data of the closed sprint never follow the task.
        $sprintAfter = $this->closedSprintJson();
        self::assertSame(
            array_column($sprintBefore['items'], 'occurrence'),
            array_column($sprintAfter['items'], 'occurrence'),
        );
        self::assertSame($sprintBefore['team'], $sprintAfter['team']);
    }

    public function testADoneTaskThatNeverTookPartInASprintIsNotLocked(): void
    {
        $this->setUpTeams();
        $task = $this->persistTask(TaskStatus::Done);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Renamed']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Renamed', $this->connection()->fetchOne('SELECT title FROM task WHERE id = ?', [$task->getId()]));
    }

    /**
     * Done in sprint 2 (active) after an unfinished sprint 1 (closed): the active sprint rules apply,
     * unchanged (approvals allowed, edits refused without the closing code).
     */
    public function testADoneTaskInAnActiveSprintFollowsTheActiveSprintRules(): void
    {
        $this->setUpTeams();
        $task = $this->persistTask(TaskStatus::InProgress);
        $em = $this->entityManager();
        $team = $this->managedTeam($this->core);
        $first = new Sprint($team, 1, 'Sprint 1 '.$this->suffix, new \DateTimeImmutable('-20 days'));
        $em->persist($first);
        $em->persist(SprintOccurrence::planned($first, $this->managedTask($task), 3.0));
        $em->flush();
        $first->close(new \DateTimeImmutable('-10 days'));
        $em->flush();
        $second = new Sprint($team, 2, 'Sprint 2 '.$this->suffix, new \DateTimeImmutable('-9 days'));
        $em->persist($second);
        $em->persist(SprintOccurrence::planned($second, $this->managedTask($task), 3.0));
        $this->managedTask($task)->moveToStatus(TaskStatus::Done);
        $em->flush();
        $this->loginAs('carol@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/approval');
        self::assertResponseIsSuccessful();
        self::assertContains($this->carol->getId(), $this->approverIds($task));

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Renamed']);
        self::assertResponseStatusCodeSame(409);
        self::assertNotSame(self::CODE, $this->responseJson()['code'] ?? null);
    }

    // ---------------------------------------------------------------- other guards unchanged

    public function testAnUnknownTaskIsStillNotFound(): void
    {
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/999999999', ['title' => 'Renamed']);
        self::assertResponseStatusCodeSame(404);
        $this->client->jsonRequest('POST', '/api/tasks/999999999/approval');
        self::assertResponseStatusCodeSame(404);
    }

    public function testValidationErrorsKeepTheirStatusOnAnEditableTask(): void
    {
        $this->frozenTask(TaskStatus::InProgress);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$this->task->getId(), ['title' => '   ']);

        self::assertResponseStatusCodeSame(422);
    }

    // ---------------------------------------------------------------- assertions

    private function assertLockedAfterClosing(): void
    {
        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->responseJson();
        self::assertIsString($json['error'] ?? null);
        self::assertNotSame('', $json['error']);
        self::assertSame(self::CODE, $json['code'] ?? null);
    }

    /**
     * Everything the refused attempts must leave untouched, read from the database.
     *
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        $connection = $this->connection();
        $id = $this->task->getId();

        return [
            'task' => $connection->fetchAssociative('SELECT title, description, dod, story_points, status, project_id, team_id, type_id, backlog_position FROM task WHERE id = ?', [$id]),
            'approvals' => $connection->fetchAllAssociative('SELECT developer_id, approved_at FROM approval WHERE task_id = ? ORDER BY developer_id', [$id]),
            'attachments' => $connection->fetchAllAssociative('SELECT id, original_name, context FROM attachment WHERE task_id = ? ORDER BY id', [$id]),
            'sprint' => $connection->fetchAssociative('SELECT * FROM sprint WHERE id = ?', [$this->sprint->getId()]),
            'occurrences' => $connection->fetchAllAssociative('SELECT * FROM sprint_occurrence WHERE task_id = ? ORDER BY id', [$id]),
        ];
    }

    /**
     * @return array<mixed> GET /api/sprints/{id} of the closed sprint
     */
    private function closedSprintJson(): array
    {
        $this->client->jsonRequest('GET', '/api/sprints/'.$this->sprint->getId());
        self::assertResponseIsSuccessful();

        return $this->responseJson();
    }

    /**
     * @return list<int>
     */
    private function approverIds(?Task $task = null): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT developer_id FROM approval WHERE task_id = ? ORDER BY developer_id', [($task ?? $this->task)->getId()]));
    }

    /**
     * @return list<int>
     */
    private function assigneeIds(): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT developer_id FROM task_assignment WHERE task_id = ? ORDER BY developer_id', [$this->task->getId()]));
    }

    // ---------------------------------------------------------------- fixtures

    /**
     * The task (created by Alice, 3 story points, approved by Bob, one direct attachment uploaded
     * by Bob) takes part in sprint 1 of Core, closed through SprintClosing with the given status.
     * Fixtures are created before the first request (the kernel is rebooted between requests).
     */
    private function frozenTask(TaskStatus $status = TaskStatus::Done): void
    {
        $this->setUpTeams();
        $this->task = $this->persistTask($status, approvers: [$this->bob]);
        $this->attachment = $this->storage()->storeForTask($this->managedTask($this->task), $this->managedDeveloper($this->bob), 'evidence.txt', 'evidence');

        $em = $this->entityManager();
        $this->sprint = new Sprint($this->managedTeam($this->core), 1, 'Sprint 1 '.$this->suffix, new \DateTimeImmutable('-10 days'));
        $em->persist($this->sprint);
        $em->persist(SprintOccurrence::planned($this->sprint, $this->managedTask($this->task), 3.0));
        $em->flush();

        $done = TaskStatus::Done === $status;
        /** @var SprintClosing $closing */
        $closing = static::getContainer()->get('test.'.SprintClosing::class);
        $closing->close((int) $this->core->getId(), [
            (int) $this->task->getId() => $done
                ? ['done' => 3.0, 'remaining' => null]
                : ['done' => 1.0, 'remaining' => 2.0, 'comment' => 'Not finished'],
        ], $this->managedDeveloper($this->alice));
        $em->clear();
    }

    /** Core (Feature and Bug, 1 approval required) and Platform (Feature). */
    private function setUpTeams(): void
    {
        $em = $this->entityManager();
        $this->core = new Team('Core '.$this->suffix);
        $this->platform = new Team('Platform '.$this->suffix);
        $this->feature = new TaskType('Feature '.$this->suffix);
        $this->bug = new TaskType('Bug '.$this->suffix);
        foreach ([[$this->core, $this->feature], [$this->core, $this->bug], [$this->platform, $this->feature]] as [$team, $type]) {
            $association = new TeamTaskType($team, $type);
            $association->changeRequiredApprovals(1);
            $association->changeStoryPointsRequired(false);
            $em->persist($association);
        }
        foreach ([$this->core, $this->platform, $this->feature, $this->bug] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
    }

    /**
     * @param list<Developer> $approvers
     */
    private function persistTask(TaskStatus $status, array $approvers = []): Task
    {
        $em = $this->entityManager();
        $project = $this->persistProject();
        $task = new Task('Frozen task', $project, $this->managedTeam($this->core), $this->managedType($this->feature), $this->managedDeveloper($this->alice));
        $task->setBacklogPosition(0);
        $task->setStoryPoints(3.0);
        $task->setDescription(self::document('Original description'));
        $task->setDod(self::document('Original DoD'));
        foreach ($approvers as $approver) {
            $task->approve($this->managedDeveloper($approver));
        }
        $task->moveToStatus($status);
        $em->persist($task);
        $em->flush();

        return $task;
    }

    private function persistProject(): Project
    {
        $project = new Project('Project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $this->entityManager()->persist($project);
        $this->entityManager()->flush();

        return $project;
    }

    private function managedTeam(Team $team): Team
    {
        $managed = $this->entityManager()->find(Team::class, $team->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function managedType(TaskType $type): TaskType
    {
        $managed = $this->entityManager()->find(TaskType::class, $type->getId());
        self::assertNotNull($managed);

        return $managed;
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
        $path = tempnam(sys_get_temp_dir(), 'kanbai-117-upload-');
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
