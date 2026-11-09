<?php

namespace App\Tests\Functional\Deactivation;

use App\Domain\Task\TaskStatus;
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
use Symfony\Component\BrowserKit\Cookie;

/**
 * TASK 120: a developer deactivated while his session is open cannot act on tasks any more
 * (TASK 017), and another active developer can still unblock his tasks (TASK 042).
 *
 * Scenario of every refusal test: Carol logs in (her cookies are kept), Bob deactivates her
 * through the API, then Carol's browser (session opened before the deactivation) calls the
 * action. Expected: 401 or 403 with a JSON {"error"}, and nothing changes on the task.
 *
 * Two "browsers" are simulated with one KernelBrowser by saving and restoring its cookie jar
 * (see AccountDeactivationApiTest).
 */
final class DeactivatedSessionTaskActionsApiTest extends WebTestCase
{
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

    // ------------------------------------------------------------------- reproduction

    public function testADeactivatedAssigneeWithAnOpenSessionCannotUnblock(): void
    {
        $task = $this->persistTask(assignees: [$this->carol], blocked: true);
        $carolBrowser = $this->openSessionThenDeactivateCarol();

        $this->useBrowser($carolBrowser);
        $this->client->request('POST', '/api/tasks/'.$task->getId().'/unblock', server: ['CONTENT_TYPE' => 'application/json'], content: '');

        $this->assertRefused();
        $state = $this->taskSeenByBob($task);
        self::assertTrue($state['blocked']);
        self::assertSame([$this->carol->getId()], array_column($state['assignees'], 'id'));
    }

    public function testADeactivatedNonAssigneeWithAnOpenSessionCannotUnblockByTakingTheTask(): void
    {
        $task = $this->persistTask(assignees: [$this->alice], blocked: true);
        $carolBrowser = $this->openSessionThenDeactivateCarol();

        $this->useBrowser($carolBrowser);
        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/unblock', ['assignment' => 'replace_first']);

        $this->assertRefused();
        $state = $this->taskSeenByBob($task);
        self::assertTrue($state['blocked']);
        self::assertSame([$this->alice->getId()], array_column($state['assignees'], 'id'));
    }

    public function testTheSessionStaysClosedAfterTheRefusal(): void
    {
        $task = $this->persistTask(assignees: [$this->carol], blocked: true);
        $carolBrowser = $this->openSessionThenDeactivateCarol();

        $this->useBrowser($carolBrowser);
        $this->client->request('POST', '/api/tasks/'.$task->getId().'/unblock', server: ['CONTENT_TYPE' => 'application/json'], content: '');
        $this->assertRefused();

        // The same cookies do not give access any more (the session is invalidated).
        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(401);
    }

    // --------------------------------------------------------------- other actions refused

    public function testADeactivatedAssigneeWithAnOpenSessionCannotBlock(): void
    {
        $task = $this->persistTask(assignees: [$this->carol]);
        $carolBrowser = $this->openSessionThenDeactivateCarol();

        $this->useBrowser($carolBrowser);
        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/block', ['comment' => 'Waiting for the vendor']);

        $this->assertRefused();
        self::assertFalse($this->taskSeenByBob($task)['blocked']);
    }

    public function testADeactivatedAssigneeWithAnOpenSessionCannotChangeTheStatus(): void
    {
        $task = $this->persistTask(assignees: [$this->carol]);
        $carolBrowser = $this->openSessionThenDeactivateCarol();

        $this->useBrowser($carolBrowser);
        $this->client->jsonRequest('PUT', '/api/tasks/'.$task->getId().'/status', ['status' => 'in_progress']);

        $this->assertRefused();
        self::assertSame('todo', $this->taskSeenByBob($task)['status']);
    }

    public function testADeactivatedDeveloperWithAnOpenSessionCannotAssignHimself(): void
    {
        $task = $this->persistTask();
        $carolBrowser = $this->openSessionThenDeactivateCarol();

        $this->useBrowser($carolBrowser);
        $this->client->request('POST', '/api/tasks/'.$task->getId().'/assignees/me');

        $this->assertRefused();
        self::assertSame([], $this->taskSeenByBob($task)['assignees']);
    }

    public function testADeactivatedDeveloperWithAnOpenSessionCannotApprove(): void
    {
        $task = $this->persistTask(requiredApprovals: 1);
        $carolBrowser = $this->openSessionThenDeactivateCarol();

        $this->useBrowser($carolBrowser);
        $this->client->request('POST', '/api/tasks/'.$task->getId().'/approval');

        $this->assertRefused();
        self::assertSame(0, $this->taskSeenByBob($task)['approvalCount']);
    }

    public function testADeactivatedDeveloperWithAnOpenSessionCannotComment(): void
    {
        $task = $this->persistTask(assignees: [$this->carol]);
        $carolBrowser = $this->openSessionThenDeactivateCarol();

        $this->useBrowser($carolBrowser);
        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/comments', ['content' => self::doc('Still here')]);

        $this->assertRefused();
        $this->loginAs('bob@example.com');
        $this->client->request('GET', '/api/tasks/'.$task->getId().'/comments');
        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->responseJson());
    }

    // ------------------------------------------------- non-regression: TASK 042 replacement

    public function testAnotherActiveDeveloperReplacesTheDeactivatedSoleAssigneeAndUnblocks(): void
    {
        $task = $this->persistTask(assignees: [$this->carol], blocked: true);
        $this->openSessionThenDeactivateCarol();

        // Bob's browser is the current one (he deactivated Carol). Without a choice he is offered
        // to replace the deactivated first assignee.
        $this->client->request('POST', '/api/tasks/'.$task->getId().'/unblock', server: ['CONTENT_TYPE' => 'application/json'], content: '');
        self::assertResponseStatusCodeSame(409);
        $refused = $this->responseJson();
        self::assertSame('assignment_choice_required', $refused['code']);
        self::assertSame(['self', 'replace_first'], $refused['options']);

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/unblock', ['assignment' => 'replace_first']);

        self::assertResponseStatusCodeSame(200);
        $json = $this->responseJson();
        self::assertFalse($json['blocked']);
        self::assertSame([$this->bob->getId()], array_column($json['assignees'], 'id'));
    }

    public function testAnActiveCoAssigneeUnblocksATaskWhoseOtherAssigneeIsDeactivated(): void
    {
        $task = $this->persistTask(assignees: [$this->carol, $this->bob], blocked: true);
        $this->openSessionThenDeactivateCarol();

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/unblock', server: ['CONTENT_TYPE' => 'application/json'], content: '');

        self::assertResponseStatusCodeSame(200);
        $json = $this->responseJson();
        self::assertFalse($json['blocked']);
        self::assertSame([$this->carol->getId(), $this->bob->getId()], array_column($json['assignees'], 'id'));
    }

    // ---------------------------------------------------------------------- helpers

    /**
     * Carol logs in (session checked with GET /api/me), then Bob logs in with another browser and
     * deactivates her through the API. Returns Carol's cookies; Bob's browser stays current.
     *
     * @return list<Cookie>
     */
    private function openSessionThenDeactivateCarol(): array
    {
        $carolBrowser = $this->loginAs('carol@example.com');
        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(200);

        $this->loginAs('bob@example.com');
        $this->client->request('POST', '/api/developers/'.$this->carol->getId().'/deactivate');
        self::assertResponseStatusCodeSame(200);

        return $carolBrowser;
    }

    /**
     * The refusal of a deactivated session: 401 (session invalidated by the firewall) or 403
     * (refused by the use case), JSON with an "error" key.
     */
    private function assertRefused(): void
    {
        $status = $this->client->getResponse()->getStatusCode();
        self::assertContains($status, [401, 403], \sprintf('Expected 401 or 403, got %d.', $status));
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
    }

    /**
     * The task as Bob sees it (GET /api/tasks/{id} with a fresh login).
     *
     * @return array<string, mixed>
     */
    private function taskSeenByBob(Task $task): array
    {
        $this->loginAs('bob@example.com');
        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);

        return $this->responseJson();
    }

    /**
     * A "todo" task created by Alice in a new team, type (associated) and project, with the given
     * assignees (in that order), blocked by Alice when $blocked.
     *
     * @param list<Developer> $assignees
     */
    private function persistTask(array $assignees = [], bool $blocked = false, int $requiredApprovals = 0): Task
    {
        $em = $this->entityManager();
        $team = new Team('Core '.$this->suffix);
        $type = new TaskType('Feature '.$this->suffix);
        $project = new Project('Deactivation '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $task = new Task('Wait for the vendor', $project, $team, $type, $this->managed($this->alice));
        foreach ($assignees as $assignee) {
            $task->assign($this->managed($assignee));
        }
        (new \ReflectionProperty(Task::class, 'status'))->setValue($task, TaskStatus::ToDo);
        if ($blocked) {
            $task->block($this->managed($this->alice), 'Waiting for the vendor');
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

    /**
     * Logs in with a fresh browser (empty cookie jar) and returns its cookies.
     *
     * @return list<Cookie>
     */
    private function loginAs(string $email): array
    {
        $this->client->getCookieJar()->clear();
        $this->client->jsonRequest('POST', '/api/login', ['email' => $email, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);

        return array_values($this->client->getCookieJar()->all());
    }

    /**
     * @param list<Cookie> $cookies
     */
    private function useBrowser(array $cookies): void
    {
        $jar = $this->client->getCookieJar();
        $jar->clear();
        foreach ($cookies as $cookie) {
            $jar->set($cookie);
        }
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
     * @return array<string, mixed>
     */
    private static function doc(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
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
