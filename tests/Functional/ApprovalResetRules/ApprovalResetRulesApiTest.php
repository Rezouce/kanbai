<?php

namespace App\Tests\Functional\ApprovalResetRules;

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
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * TASK 031: approval reset rules on task modification, through the API.
 *
 * "Reset" = ALL the approvals of the task are removed; applied only when the task is Ready for
 * work AND in the backlog (not in an active sprint) at the moment of the change.
 *
 * PATCH /api/tasks/{id} (TASK 027/028 partial update, 200 with the task JSON):
 * - an ACTUAL change of "title", "description", "dod" or "storyPoints" resets the approvals; a
 *   value equal to the current one (title equal after trim, identical JSON document, same story
 *   points) is not a change and keeps them. A task that is not ready keeps its approvals.
 * - new optional fields, absent = unchanged, both keep the approvals:
 *   - "projectId": an active project, else 422 {"error"} (unknown or archived);
 *   - "typeId": a non-deleted type associated with the task's team, else 422 {"error"} (unknown,
 *     deleted or not associated). Readiness is re-evaluated with the rules of the new (team, type)
 *     association: "readyForWork" / "requiredApprovals" of the response follow the new type,
 *     "approvalCount" is unchanged.
 *   On 422 nothing is changed (the other fields of the same request included).
 * - A task in an active sprint is locked: any PATCH changing a field (title, description, dod,
 *   storyPoints, projectId, typeId) -> 409 {"error"}, nothing changed, approvals kept. A task whose
 *   sprint is closed (back in the backlog) is editable again and follows the reset rules.
 *
 * Unchanged (regression only): adding a direct attachment keeps the approvals, deleting or
 * replacing one resets them (TASK 029); adding a comment and its attachments keeps them (TASK 030).
 */
final class ApprovalResetRulesApiTest extends WebTestCase
{
    use TestStorageDirectoryTrait;

    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;
    private Developer $alice;
    private Developer $bob;
    private Developer $carol;
    /** @var list<string> */
    private array $temporaryFiles = [];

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

    // ---------------------------------------------------------------- actual content changes

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function contentChanges(): iterable
    {
        yield 'title' => [['title' => 'Fix the signup page']];
        yield 'description' => [['description' => self::doc('New description')]];
        yield 'description cleared' => [['description' => null]];
        yield 'dod' => [['dod' => self::doc('New DoD')]];
        yield 'dod cleared' => [['dod' => null]];
        yield 'story points' => [['storyPoints' => 5]];
        yield 'story points cleared' => [['storyPoints' => null]];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('contentChanges')]
    public function testAnActualContentChangeResetsTheApprovalsOfAReadyTaskInTheBacklog(array $payload): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob, $this->carol]);
        $this->loginAs('alice@example.com');

        $json = $this->patch($task, $payload);

        self::assertSame(0, $json['approvalCount']);
        self::assertFalse($json['readyForWork']);
        self::assertSame(0, $this->countApprovals($task));
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('contentChanges')]
    public function testAnActualContentChangeKeepsTheApprovalsOfATaskThatIsNotReady(array $payload): void
    {
        $task = $this->persistTask(requiredApprovals: 3, approvers: [$this->bob, $this->carol]);
        $this->loginAs('alice@example.com');

        $json = $this->patch($task, $payload);

        self::assertSame(2, $json['approvalCount']);
        self::assertSame(2, $this->countApprovals($task));
    }

    public function testTheChangeIsAppliedAlongWithTheReset(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob]);
        $this->loginAs('alice@example.com');

        $json = $this->patch($task, ['title' => 'Fix the signup page', 'dod' => self::doc('New DoD')]);

        self::assertSame('Fix the signup page', $json['title']);
        self::assertSame(self::doc('New DoD'), $json['dod']);
        self::assertSame('Fix the signup page', $this->connection()->fetchOne('SELECT title FROM task WHERE id = ?', [$task->getId()]));
        self::assertSame(0, $this->countApprovals($task));
    }

    // ---------------------------------------------------------------- same values

    /**
     * Values equal to those of persistTask() (title "Fix the login page", description
     * doc('Old description'), DoD doc('Old DoD'), story points 3.5).
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function sameValues(): iterable
    {
        yield 'same title' => [['title' => 'Fix the login page']];
        yield 'same title after trim' => [['title' => "  Fix the login page \n"]];
        yield 'same description' => [['description' => self::doc('Old description')]];
        yield 'same dod' => [['dod' => self::doc('Old DoD')]];
        yield 'same story points' => [['storyPoints' => 3.5]];
        yield 'everything the same' => [[
            'title' => 'Fix the login page',
            'description' => self::doc('Old description'),
            'dod' => self::doc('Old DoD'),
            'storyPoints' => 3.5,
        ]];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('sameValues')]
    public function testSendingTheCurrentValuesDoesNotResetTheApprovals(array $payload): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob, $this->carol]);
        $this->loginAs('alice@example.com');

        $json = $this->patch($task, $payload);

        self::assertSame(2, $json['approvalCount']);
        self::assertTrue($json['readyForWork']);
        self::assertSame(2, $this->countApprovals($task));
    }

    public function testAnIntegerEqualToTheCurrentStoryPointsDoesNotResetTheApprovals(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob], storyPoints: 5.0);
        $this->loginAs('alice@example.com');

        $this->patch($task, ['storyPoints' => 5]);

        self::assertSame(1, $this->countApprovals($task));
    }

    // ---------------------------------------------------------------- project change

    public function testAProjectChangeKeepsTheApprovals(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob, $this->carol]);
        $other = $this->persistProject('Other');
        $this->loginAs('alice@example.com');

        $json = $this->patch($task, ['projectId' => $other->getId()]);

        self::assertSame(['id' => $other->getId(), 'name' => $other->getName()], $json['project']);
        self::assertSame(2, $json['approvalCount']);
        self::assertTrue($json['readyForWork']);
        self::assertSame($other->getId(), $this->storedInt($task, 'project_id'));
        self::assertSame(2, $this->countApprovals($task));
    }

    public function testAnArchivedProjectIsRejectedAndNothingChanges(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob]);
        $projectId = (int) $task->getProject()->getId();
        $archived = $this->persistProject('Archived');
        $archived->archive();
        $this->entityManager()->flush();
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Fix the signup page', 'projectId' => $archived->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $this->responseJson());
        $this->assertUnchanged($task, $projectId, approvals: 1);
    }

    public function testAnUnknownProjectIsRejectedAndNothingChanges(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob]);
        $projectId = (int) $task->getProject()->getId();
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Fix the signup page', 'projectId' => 999999999]);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $this->responseJson());
        $this->assertUnchanged($task, $projectId, approvals: 1);
    }

    // ---------------------------------------------------------------- type change

    public function testATypeChangeKeepsTheApprovalsAndReevaluatesReadiness(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob, $this->carol]);
        $stricter = $this->persistType('Stricter', $task->getTeam(), requiredApprovals: 3);
        $this->loginAs('alice@example.com');

        $json = $this->patch($task, ['typeId' => $stricter->getId()]);

        self::assertSame(['id' => $stricter->getId(), 'name' => $stricter->getName()], $json['type']);
        self::assertSame(2, $json['approvalCount']);
        self::assertSame(3, $json['requiredApprovals']);
        self::assertFalse($json['readyForWork']);
        self::assertSame($stricter->getId(), $this->storedInt($task, 'type_id'));
        self::assertSame(2, $this->countApprovals($task));
    }

    public function testATypeChangeCanMakeATaskReadyWithItsCurrentApprovals(): void
    {
        $task = $this->persistTask(requiredApprovals: 3, approvers: [$this->bob, $this->carol]);
        $looser = $this->persistType('Looser', $task->getTeam(), requiredApprovals: 2);
        $this->loginAs('alice@example.com');

        $json = $this->patch($task, ['typeId' => $looser->getId()]);

        self::assertSame(2, $json['approvalCount']);
        self::assertSame(2, $json['requiredApprovals']);
        self::assertTrue($json['readyForWork']);
        self::assertSame(2, $this->countApprovals($task));
    }

    public function testATypeNotAssociatedWithTheTeamIsRejectedAndNothingChanges(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob]);
        $foreign = $this->persistType('Foreign', $this->persistTeam('Foreign'), requiredApprovals: 0);
        $typeId = (int) $task->getType()->getId();
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Fix the signup page', 'typeId' => $foreign->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $this->responseJson());
        $this->assertUnchanged($task, (int) $task->getProject()->getId(), approvals: 1);
        self::assertSame($typeId, $this->storedInt($task, 'type_id'));
    }

    public function testADeletedTypeIsRejectedAndNothingChanges(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob]);
        $deleted = $this->persistType('Deleted', $task->getTeam(), requiredApprovals: 0);
        $deleted->markAsDeleted();
        $this->entityManager()->flush();
        $typeId = (int) $task->getType()->getId();
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Fix the signup page', 'typeId' => $deleted->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $this->responseJson());
        $this->assertUnchanged($task, (int) $task->getProject()->getId(), approvals: 1);
        self::assertSame($typeId, $this->storedInt($task, 'type_id'));
    }

    public function testAnUnknownTypeIsRejected(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob]);
        $typeId = (int) $task->getType()->getId();
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['typeId' => 999999999]);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame($typeId, $this->storedInt($task, 'type_id'));
    }

    // ---------------------------------------------------------------- active sprint lock

    /**
     * @return iterable<string, array{string}>
     */
    public static function lockedFields(): iterable
    {
        yield 'title' => ['title'];
        yield 'description' => ['description'];
        yield 'dod' => ['dod'];
        yield 'story points' => ['storyPoints'];
        yield 'project' => ['projectId'];
        yield 'type' => ['typeId'];
    }

    #[DataProvider('lockedFields')]
    public function testATaskInAnActiveSprintIsLocked(string $field): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob, $this->carol], inActiveSprint: true);
        $projectId = (int) $task->getProject()->getId();
        $typeId = (int) $task->getType()->getId();
        $value = match ($field) {
            'title' => 'Fix the signup page',
            'description' => self::doc('New description'),
            'dod' => self::doc('New DoD'),
            'storyPoints' => 8,
            'projectId' => $this->persistProject('Other')->getId(),
            'typeId' => $this->persistType('Sibling', $task->getTeam(), requiredApprovals: 0)->getId(),
        };
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), [$field => $value]);

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        $this->assertUnchanged($task, $projectId, approvals: 2);
        self::assertSame($typeId, $this->storedInt($task, 'type_id'));
        self::assertSame(3.5, (float) $this->connection()->fetchOne('SELECT story_points FROM task WHERE id = ?', [$task->getId()]));
        self::assertSame(self::doc('Old DoD'), json_decode((string) $this->connection()->fetchOne('SELECT dod FROM task WHERE id = ?', [$task->getId()]), true));
    }

    public function testATaskWhoseSprintIsClosedIsEditableAndFollowsTheResetRules(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob], inActiveSprint: true, closeSprint: true);
        $this->loginAs('alice@example.com');

        $json = $this->patch($task, ['title' => 'Fix the signup page']);

        self::assertSame('Fix the signup page', $json['title']);
        self::assertSame(0, $json['approvalCount']);
        self::assertSame(0, $this->countApprovals($task));
    }

    public function testATaskWhoseSprintIsClosedKeepsItsApprovalsOnAProjectChange(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob], inActiveSprint: true, closeSprint: true);
        $other = $this->persistProject('Other');
        $this->loginAs('alice@example.com');

        $json = $this->patch($task, ['projectId' => $other->getId()]);

        self::assertSame($other->getId(), $json['project']['id']);
        self::assertSame(1, $this->countApprovals($task));
    }

    // ---------------------------------------------------------------- regressions (TASK 029 / 030)

    public function testAddingADirectAttachmentKeepsTheApprovals(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob]);
        $this->loginAs('carol@example.com');

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/attachments', ['anonymized' => '1'], ['file' => $this->upload('x', 'x.txt')]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $this->countApprovals($task));
    }

    public function testDeletingADirectAttachmentResetsTheApprovals(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob]);
        $attachment = $this->storage()->storeForTask($task, $this->managed($this->bob), 'x.txt', 'x');
        $this->loginAs('carol@example.com');

        $this->client->request('DELETE', '/api/attachments/'.$attachment->getId());

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->countApprovals($task));
    }

    public function testReplacingADirectAttachmentResetsTheApprovals(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob]);
        $attachment = $this->storage()->storeForTask($task, $this->managed($this->bob), 'v1.txt', 'v1');
        $this->loginAs('carol@example.com');

        $this->client->request('POST', '/api/attachments/'.$attachment->getId().'/replace', ['anonymized' => '1'], ['file' => $this->upload('v2', 'v2.txt')]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(0, $this->countApprovals($task));
    }

    public function testAddingACommentAndItsAttachmentKeepsTheApprovals(): void
    {
        $task = $this->persistTask(requiredApprovals: 1, approvers: [$this->bob]);
        $this->loginAs('carol@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/comments', ['content' => self::doc('Looks good')]);
        self::assertResponseStatusCodeSame(201);
        $commentId = $this->responseJson()['id'];
        $this->client->request('POST', '/api/comments/'.$commentId.'/attachments', ['anonymized' => '1'], ['file' => $this->upload('some logs', 'logs.txt')]);
        self::assertResponseStatusCodeSame(201);

        self::assertSame(1, $this->countApprovals($task));
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string, mixed> */
    private static function doc(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function patch(Task $task, array $payload): array
    {
        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), $payload);
        self::assertResponseStatusCodeSame(200);

        return $this->responseJson();
    }

    /**
     * A task "Fix the login page" created by Alice, with a description, a DoD and 3.5 story
     * points, whose type is associated with its own team with the given rule. Fixtures must be
     * created before the first request (the kernel is rebooted between requests).
     *
     * @param list<Developer> $approvers
     */
    private function persistTask(int $requiredApprovals, array $approvers = [], bool $inActiveSprint = false, bool $closeSprint = false, ?float $storyPoints = 3.5): Task
    {
        $entityManager = $this->entityManager();
        $team = $this->persistTeam('Main');
        $type = $this->persistType('Main', $team, $requiredApprovals);
        $project = $this->persistProject('Main');
        $task = new Task('Fix the login page', $project, $team, $type, $this->managed($this->alice));
        $task->setDescription(self::doc('Old description'));
        $task->setDod(self::doc('Old DoD'));
        $task->setStoryPoints($storyPoints);
        $entityManager->persist($task);
        foreach ($approvers as $approver) {
            $task->approve($this->managed($approver));
        }
        if ($inActiveSprint) {
            $sprint = new Sprint($team, 1, 'Sprint 1 - '.$this->suffix.' '.bin2hex(random_bytes(3)));
            $entityManager->persist($sprint);
            $entityManager->persist(SprintOccurrence::planned($sprint, $task, null));
            if ($closeSprint) {
                $entityManager->flush();
                $sprint->close();
            }
        }
        $entityManager->flush();

        return $task;
    }

    private function persistProject(string $name): Project
    {
        $project = new Project(sprintf('Task 031 %s project %s %s', $name, $this->suffix, bin2hex(random_bytes(3))));
        $this->entityManager()->persist($project);
        $this->entityManager()->flush();

        return $project;
    }

    private function persistTeam(string $name): Team
    {
        $team = new Team(sprintf('Task 031 %s team %s %s', $name, $this->suffix, bin2hex(random_bytes(3))));
        $this->entityManager()->persist($team);
        $this->entityManager()->flush();

        return $team;
    }

    private function persistType(string $name, Team $team, int $requiredApprovals): TaskType
    {
        $type = new TaskType(sprintf('Task 031 %s type %s %s', $name, $this->suffix, bin2hex(random_bytes(3))));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $this->entityManager()->persist($type);
        $this->entityManager()->persist($association);
        $this->entityManager()->flush();

        return $type;
    }

    private function assertUnchanged(Task $task, int $projectId, int $approvals): void
    {
        self::assertSame('Fix the login page', $this->connection()->fetchOne('SELECT title FROM task WHERE id = ?', [$task->getId()]));
        self::assertSame(self::doc('Old description'), json_decode((string) $this->connection()->fetchOne('SELECT description FROM task WHERE id = ?', [$task->getId()]), true));
        self::assertSame($projectId, $this->storedInt($task, 'project_id'));
        self::assertSame($approvals, $this->countApprovals($task));
    }

    private function storedInt(Task $task, string $column): int
    {
        return (int) $this->connection()->fetchOne(sprintf('SELECT %s FROM task WHERE id = ?', $column), [$task->getId()]);
    }

    private function countApprovals(Task $task): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM approval WHERE task_id = ?', [$task->getId()]);
    }

    private function upload(string $content, string $originalName): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'kanbai-031-upload-');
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
