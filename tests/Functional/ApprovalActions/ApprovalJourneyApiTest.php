<?php

namespace App\Tests\Functional\ApprovalActions;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 095: the approval journey as the task detail page drives it (GET /api/tasks/{id}, then
 * POST / DELETE /api/tasks/{id}/approval, then GET /api/tasks/{id} again).
 *
 * - The detail offers "approve" to a developer who is not the creator and has not approved yet,
 *   never to the creator (whose POST is refused with 409 {"error"}, nothing recorded).
 * - After POST: the response carries the new approvalCount / readyForWork, and the detail lists
 *   the developer among the approvers and offers "withdrawApproval" instead of "approve".
 * - After DELETE: the developer is no longer an approver, "approve" is offered again, the other
 *   approvals are kept.
 * - "approvals" lists the approvers of deactivated accounts with their name, and they still count.
 */
final class ApprovalJourneyApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testADeveloperApprovesThenWithdrawsFromTheDetail(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, requiredApprovals: 2, approvers: [$carol]);
        $this->loginAs('bob@example.com');

        $detail = $this->show($task);
        self::assertTrue($detail['actions']['approve']);
        self::assertFalse($detail['actions']['withdrawApproval']);
        self::assertSame(1, $detail['approvalCount']);
        self::assertSame(2, $detail['requiredApprovals']);
        self::assertFalse($detail['readyForWork']);

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/approval');
        self::assertResponseStatusCodeSame(200);
        $response = $this->responseJson();
        self::assertSame(2, $response['approvalCount']);
        self::assertTrue($response['readyForWork']);

        $detail = $this->show($task);
        self::assertSame([$carol->getId(), $bob->getId()], array_column($detail['approvals'], 'id'));
        self::assertFalse($detail['actions']['approve']);
        self::assertTrue($detail['actions']['withdrawApproval']);
        self::assertSame(2, $detail['approvalCount']);
        self::assertTrue($detail['readyForWork']);

        $this->client->request('DELETE', '/api/tasks/'.$task->getId().'/approval');
        self::assertResponseStatusCodeSame(200);
        $response = $this->responseJson();
        self::assertSame(1, $response['approvalCount']);
        self::assertFalse($response['readyForWork']);

        $detail = $this->show($task);
        self::assertSame([$carol->getId()], array_column($detail['approvals'], 'id'));
        self::assertTrue($detail['actions']['approve']);
        self::assertFalse($detail['actions']['withdrawApproval']);
        self::assertSame(1, $detail['approvalCount']);
        self::assertFalse($detail['readyForWork']);
    }

    public function testTheCreatorIsNotOfferedTheApprovalAndIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, requiredApprovals: 1);
        $this->loginAs('alice@example.com');

        $detail = $this->show($task);
        self::assertFalse($detail['actions']['approve']);
        self::assertFalse($detail['actions']['withdrawApproval']);

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/approval');
        self::assertResponseStatusCodeSame(409);
        self::assertIsString($this->responseJson()['error'] ?? null);

        $detail = $this->show($task);
        self::assertSame([], $detail['approvals']);
        self::assertSame(0, $detail['approvalCount']);
        self::assertFalse($detail['readyForWork']);
    }

    public function testApproversOfDeactivatedAccountsAreListedWithTheirNameAndCounted(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $dave = $this->register('dave@example.com', 'Dave');
        $task = $this->persistTask($alice, requiredApprovals: 1, approvers: [$dave]);
        $managedDave = $this->managed($dave);
        $managedDave->deactivate();
        $this->entityManager()->flush();
        $this->loginAs('bob@example.com');

        $detail = $this->show($task);

        self::assertCount(1, $detail['approvals']);
        self::assertSame($dave->getId(), $detail['approvals'][0]['id']);
        self::assertSame('Dave', $detail['approvals'][0]['name']);
        self::assertSame(1, $detail['approvalCount']);
        self::assertTrue($detail['readyForWork']);
        self::assertTrue($detail['actions']['approve']);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array<string, mixed>
     */
    private function show(Task $task): array
    {
        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);

        return $this->responseJson();
    }

    /**
     * A backlog task of $creator in a new team, type (associated) and project, with the given
     * approvers (in that order).
     *
     * @param list<Developer> $approvers
     */
    private function persistTask(Developer $creator, int $requiredApprovals, array $approvers = []): Task
    {
        $em = $this->entityManager();
        $team = new Team('Journey '.$this->suffix);
        $type = new TaskType('Journey type '.$this->suffix);
        $project = new Project('Approval journey '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $task = new Task('Approve me from the detail', $project, $team, $type, $this->managed($creator));
        foreach ($approvers as $approver) {
            $task->approve($this->managed($approver));
        }
        foreach ([$team, $type, $project, $association, $task] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        return $task;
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
