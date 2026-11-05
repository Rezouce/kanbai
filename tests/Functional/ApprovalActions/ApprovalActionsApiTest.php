<?php

namespace App\Tests\Functional\ApprovalActions;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use App\Tests\Functional\TaskViewComparisonTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 038: approval actions through the API.
 *
 * - POST /api/tasks/{id}/approval (authenticated) -> 200 with the task JSON (same shape as
 *   GET /api/tasks/{id}), "approvalCount" and "readyForWork" already updated: the logged-in
 *   developer approves the task; idempotent (already approved -> 200, still one approval).
 *   The task creator -> 409 {"error"}, nothing recorded.
 * - DELETE /api/tasks/{id}/approval (authenticated) -> 200 with the task JSON: withdraws the
 *   logged-in developer's OWN approval (the others are untouched); not approved -> 200 (no-op).
 * - Nobody approves or withdraws on behalf of someone else: no mutating route on
 *   /api/tasks/{id}/approval/{developerId}, /api/tasks/{id}/approvals/{developerId} nor
 *   /api/tasks/{id}/approvals (404 or 405, nothing changes).
 * - Ready for work is recomputed immediately (required approvals of the team/type association).
 * - Approvals and comments are independent: approving creates no comment, commenting approves
 *   nothing.
 * - Archived task -> 409 {"error"} for both actions, approvals unchanged. Blocked tasks and
 *   tasks in an active sprint -> 200 (allowed).
 * - Anonymous -> 401; unknown task -> 404 {"error"}; nothing changes.
 */
final class ApprovalActionsApiTest extends WebTestCase
{
    use TaskViewComparisonTrait;

    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ---------------------------------------------------------------- approve

    public function testADeveloperApprovesATask(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, requiredApprovals: 2);
        $this->loginAs('bob@example.com');

        $json = $this->approve($task);

        self::assertSame($task->getId(), $json['id']);
        self::assertSame(1, $json['approvalCount']);
        self::assertFalse($json['readyForWork']);
        self::assertSame([$bob->getId()], $this->storedApproverIds($task));
        self::assertTaskViewSameAsDetail($json, $this->show($task));
    }

    public function testApprovingAgainIsIdempotent(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice);
        $this->loginAs('bob@example.com');
        $this->approve($task);
        $original = $this->storedApproval($task, $bob);

        $json = $this->approve($task);

        self::assertSame(1, $json['approvalCount']);
        self::assertSame([$bob->getId()], $this->storedApproverIds($task));
        self::assertSame($original, $this->storedApproval($task, $bob));
    }

    public function testTheCreatorCannotApprove(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);
        $this->loginAs('alice@example.com');

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/approval');

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([], $this->storedApproverIds($task));
        self::assertSame(0, $this->show($task)['approvalCount']);
    }

    // ---------------------------------------------------------------- withdraw

    public function testADeveloperWithdrawsHisOwnApprovalOnly(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, approvers: [$bob, $carol]);
        $this->loginAs('carol@example.com');

        $json = $this->withdraw($task);

        self::assertSame(1, $json['approvalCount']);
        self::assertSame([$bob->getId()], $this->storedApproverIds($task));
        self::assertTaskViewSameAsDetail($json, $this->show($task));
    }

    public function testWithdrawingWithoutHavingApprovedIsANoOp(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, approvers: [$bob]);

        foreach (['carol@example.com', 'alice@example.com'] as $email) {
            $this->loginAs($email);
            $json = $this->withdraw($task);

            self::assertSame(1, $json['approvalCount']);
            self::assertSame([$bob->getId()], $this->storedApproverIds($task));
        }
    }

    public function testAWithdrawnApprovalCanBeGivenAgain(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, approvers: [$bob, $carol]);
        $this->loginAs('bob@example.com');

        $this->withdraw($task);
        $json = $this->approve($task);

        self::assertSame(2, $json['approvalCount']);
        self::assertSame([$carol->getId(), $bob->getId()], $this->storedApproverIds($task));
    }

    // ---------------------------------------------------------------- nobody acts on behalf of someone else

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function onBehalfAttempts(): iterable
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            yield $method.' /approval/{developerId}' => [$method, '/approval/{other}'];
            yield $method.' /approvals/{developerId}' => [$method, '/approvals/{other}'];
            yield $method.' /approvals' => [$method, '/approvals'];
        }
    }

    #[DataProvider('onBehalfAttempts')]
    public function testADeveloperCannotApproveOrWithdrawOnBehalfOfSomeoneElse(string $method, string $path): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $dave = $this->register('dave@example.com', 'Dave');
        $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, approvers: [$bob]);
        $this->loginAs('carol@example.com');
        // Approving targets Dave (who has not approved), withdrawing targets Bob (who has).
        $other = 'DELETE' === $method ? $bob : $dave;

        $this->client->jsonRequest($method, '/api/tasks/'.$task->getId().str_replace('{other}', (string) $other->getId(), $path), [
            'developerId' => $other->getId(),
            'approvers' => [$dave->getId()],
        ]);

        self::assertContains($this->client->getResponse()->getStatusCode(), [404, 405]);
        self::assertSame([$bob->getId()], $this->storedApproverIds($task));
    }

    // ---------------------------------------------------------------- ready for work

    public function testReadyForWorkIsRecomputedImmediately(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, requiredApprovals: 2);
        self::assertFalse($this->show($task, 'alice@example.com')['readyForWork']);

        $this->loginAs('bob@example.com');
        $json = $this->approve($task);
        self::assertSame(1, $json['approvalCount']);
        self::assertFalse($json['readyForWork']);

        $this->loginAs('carol@example.com');
        $json = $this->approve($task);
        self::assertSame(2, $json['approvalCount']);
        self::assertTrue($json['readyForWork']);
        self::assertTrue($this->show($task)['readyForWork']);

        $json = $this->withdraw($task);
        self::assertSame(1, $json['approvalCount']);
        self::assertFalse($json['readyForWork']);
        self::assertFalse($this->show($task)['readyForWork']);
    }

    // ---------------------------------------------------------------- independence from comments

    public function testApprovingCreatesNoComment(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice);
        $this->loginAs('bob@example.com');

        $this->approve($task);
        $this->withdraw($task);
        $this->approve($task);

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM comment WHERE task_id = ?', [$task->getId()]));
        $this->client->request('GET', '/api/tasks/'.$task->getId().'/comments');
        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->responseJson());
    }

    public function testCommentingDoesNotApprove(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, requiredApprovals: 1);
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/comments', [
            'content' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'LGTM, approved']]]]],
        ]);
        self::assertResponseStatusCodeSame(201);

        $json = $this->show($task);
        self::assertSame(0, $json['approvalCount']);
        self::assertFalse($json['readyForWork']);
        self::assertSame([], $this->storedApproverIds($task));
    }

    // ---------------------------------------------------------------- task state

    public function testAnArchivedTaskCannotBeApproved(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, archived: true);
        $this->loginAs('bob@example.com');

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/approval');

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([], $this->storedApproverIds($task));
    }

    public function testApprovalsOfAnArchivedTaskCannotBeWithdrawn(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, approvers: [$bob], archived: true);
        $this->loginAs('bob@example.com');

        $this->client->request('DELETE', '/api/tasks/'.$task->getId().'/approval');

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([$bob->getId()], $this->storedApproverIds($task));
    }

    public function testABlockedTaskCanBeApprovedButIsNotReady(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, requiredApprovals: 1, blocked: true);
        $this->loginAs('bob@example.com');

        $json = $this->approve($task);

        self::assertSame(1, $json['approvalCount']);
        self::assertTrue($json['blocked']);
        self::assertFalse($json['readyForWork']);
        self::assertSame([$bob->getId()], $this->storedApproverIds($task));
    }

    public function testATaskInAnActiveSprintCanBeApprovedAndWithdrawn(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, inActiveSprint: true);
        $this->loginAs('bob@example.com');

        $json = $this->approve($task);
        self::assertSame(1, $json['approvalCount']);
        self::assertSame([$bob->getId()], $this->storedApproverIds($task));

        $json = $this->withdraw($task);
        self::assertSame(0, $json['approvalCount']);
        self::assertSame([], $this->storedApproverIds($task));
    }

    public function testAContentEditOfAReadyTaskInTheBacklogResetsTheApprovals(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, requiredApprovals: 1);
        $this->loginAs('bob@example.com');
        self::assertTrue($this->approve($task)['readyForWork']);

        $this->loginAs('alice@example.com');
        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Approve me, renamed']);
        self::assertResponseStatusCodeSame(200);
        $json = $this->responseJson();

        self::assertSame(0, $json['approvalCount']);
        self::assertFalse($json['readyForWork']);
        self::assertSame([], $this->storedApproverIds($task));
    }

    // ---------------------------------------------------------------- errors

    public function testAnonymousCannotApprove(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/approval');

        self::assertResponseStatusCodeSame(401);
        self::assertSame([], $this->storedApproverIds($task));
    }

    public function testAnonymousCannotWithdraw(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, approvers: [$bob]);

        $this->client->request('DELETE', '/api/tasks/'.$task->getId().'/approval');

        self::assertResponseStatusCodeSame(401);
        self::assertSame([$bob->getId()], $this->storedApproverIds($task));
    }

    public function testApprovingAnUnknownTaskIsNotFound(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->loginAs('alice@example.com');

        $this->client->request('POST', '/api/tasks/999999999/approval');

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM approval WHERE developer_id = ?', [$alice->getId()]));
    }

    public function testWithdrawingFromAnUnknownTaskIsNotFound(): void
    {
        $this->register('alice@example.com', 'Alice');
        $this->loginAs('alice@example.com');

        $this->client->request('DELETE', '/api/tasks/999999999/approval');

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $this->responseJson());
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array<string, mixed>
     */
    private function approve(Task $task): array
    {
        $this->client->request('POST', '/api/tasks/'.$task->getId().'/approval');
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        return $this->responseJson();
    }

    /**
     * @return array<string, mixed>
     */
    private function withdraw(Task $task): array
    {
        $this->client->request('DELETE', '/api/tasks/'.$task->getId().'/approval');
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        return $this->responseJson();
    }

    /**
     * @return array<string, mixed>
     */
    private function show(Task $task, ?string $asEmail = null): array
    {
        if (null !== $asEmail) {
            $this->loginAs($asEmail);
        }
        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);

        return $this->responseJson();
    }

    /**
     * A backlog task of $creator in a new team, type (associated) and project, with the given
     * approvers (in that order) set up directly.
     *
     * @param list<Developer> $approvers
     */
    private function persistTask(
        Developer $creator,
        int $requiredApprovals = 0,
        array $approvers = [],
        bool $archived = false,
        bool $blocked = false,
        bool $inActiveSprint = false,
    ): Task {
        $em = $this->entityManager();
        $team = new Team('Approvals '.$this->suffix);
        $type = new TaskType('Approvable '.$this->suffix);
        $project = new Project('Approval actions '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $task = new Task('Approve me', $project, $team, $type, $this->managed($creator));
        foreach ($approvers as $approver) {
            $task->approve($this->managed($approver));
        }
        if ($blocked) {
            $task->block($this->managed($creator), 'Waiting for the API');
        }
        if ($archived) {
            $task->archive($this->managed($creator), 'Obsolete');
        }
        foreach ([$team, $type, $project, $association, $task] as $entity) {
            $em->persist($entity);
        }
        if ($inActiveSprint) {
            $sprint = new Sprint($team, 1, 'Sprint 1');
            $em->persist($sprint);
            $em->persist(SprintOccurrence::planned($sprint, $task, null));
        }
        $em->flush();

        return $task;
    }

    /**
     * @return list<int>
     */
    private function storedApproverIds(Task $task): array
    {
        return array_map('intval', $this->connection()->fetchFirstColumn(
            'SELECT developer_id FROM approval WHERE task_id = ? ORDER BY approved_at, id',
            [$task->getId()],
        ));
    }

    /**
     * @return array<string, mixed>|false
     */
    private function storedApproval(Task $task, Developer $developer): array|false
    {
        return $this->connection()->fetchAssociative(
            'SELECT id, approved_at FROM approval WHERE task_id = ? AND developer_id = ?',
            [$task->getId(), $developer->getId()],
        );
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
