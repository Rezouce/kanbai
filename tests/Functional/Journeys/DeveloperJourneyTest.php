<?php

namespace App\Tests\Functional\Journeys;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Team;
use App\Entity\TaskType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;

/**
 * TASK 074: end-to-end journeys of a developer, through the JSON API only (session login).
 *
 * Each test is a complete business path, from the first action to the last observable state.
 * Business rules are covered by the feature tests; these journeys check that the steps chain.
 */
final class DeveloperJourneyTest extends WebTestCase
{
    use JourneyFixturesTrait;

    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testADeveloperIsInvitedCreatesTheirAccountAndLogsIn(): void
    {
        $inviter = $this->developer('inviter@example.com', 'Inviter');
        $this->client->loginUser($inviter);

        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'newcomer@example.com']);
        self::assertResponseStatusCodeSame(201);
        self::assertEmailCount(1);
        $token = $this->tokenFrom(self::getMailerMessage());

        $this->client->request('POST', '/api/invitations/'.$token.'/accept', ['name' => 'Newcomer', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(201);
        $createdId = $this->responseJson()['id'];
        self::assertSame('newcomer@example.com', $this->responseJson()['email']);

        $this->client->jsonRequest('POST', '/api/login', ['email' => 'newcomer@example.com', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($createdId, $this->responseJson()['id']);

        $this->client->jsonRequest('GET', '/api/me');
        self::assertResponseIsSuccessful();
        self::assertSame($createdId, $this->responseJson()['id']);

        // The invitation is consumed: the same link cannot create a second account.
        $this->client->request('POST', '/api/invitations/'.$token.'/accept', ['name' => 'Impostor', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testADeveloperCreatesATask(): void
    {
        [$team, $type] = $this->newTeamAndType('Create', 0);
        $project = $this->newProject('Create');
        $alice = $this->developer('alice@example.com', 'Alice', $team);
        $this->client->loginUser($alice);

        $this->client->jsonRequest('POST', '/api/tasks', [
            'title' => 'Fix the login page',
            'teamId' => $team->getId(),
            'typeId' => $type->getId(),
            'projectId' => $project->getId(),
            'dod' => $this->doc('The login page works on mobile.'),
        ]);

        self::assertResponseStatusCodeSame(201);
        $task = $this->responseJson();
        self::assertSame('Fix the login page', $task['title']);
        self::assertSame('todo', $task['status']);
        self::assertSame($alice->getId(), $task['creator']['id']);
        self::assertSame([], $task['assignees']);

        $this->client->jsonRequest('GET', '/api/tasks/'.$task['id']);
        self::assertResponseIsSuccessful();
        self::assertSame('Fix the login page', $this->responseJson()['title']);
    }

    public function testATaskReceivesTheRequiredApprovalsFromOtherDevelopersAndBecomesReady(): void
    {
        [$team, $type] = $this->newTeamAndType('Approval', 2);
        $project = $this->newProject('Approval');
        $alice = $this->developer('alice@example.com', 'Alice', $team);
        $bob = $this->developer('bob@example.com', 'Bob', $team);
        $carol = $this->developer('carol@example.com', 'Carol', $team);
        $taskId = $this->createTask($alice, $team, $type, $project);

        $this->client->loginUser($bob);
        $this->client->request('POST', '/api/tasks/'.$taskId.'/approval');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->responseJson()['approvalCount']);
        self::assertFalse($this->responseJson()['readyForWork']);

        $this->client->loginUser($carol);
        $this->client->request('POST', '/api/tasks/'.$taskId.'/approval');
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->responseJson()['approvalCount']);
        self::assertTrue($this->responseJson()['readyForWork']);

        // The creator cannot approve their own task.
        $this->client->loginUser($alice);
        $this->client->request('POST', '/api/tasks/'.$taskId.'/approval');
        self::assertResponseStatusCodeSame(409);

        $this->client->jsonRequest('GET', '/api/tasks/'.$taskId);
        self::assertSame(2, $this->responseJson()['approvalCount']);
        self::assertTrue($this->responseJson()['readyForWork']);
    }

    public function testATaskEntersASprintWhenItIsStartedInOneAndWhenAddedToTheActiveOne(): void
    {
        [$team, $type] = $this->newTeamAndType('Sprint entry', 0);
        $project = $this->newProject('Sprint entry');
        $alice = $this->developer('alice@example.com', 'Alice', $team);
        $this->client->loginUser($alice);
        // A new task goes to the top of the backlog: the task started with the sprint is created last,
        // so that it is the top of the backlog (TASK 164: the start takes a prefix of the backlog).
        $addedLater = $this->createTask($alice, $team, $type, $project, 'Added later');
        $startedWith = $this->createTask($alice, $team, $type, $project, 'Started with the sprint');

        $this->startSprint($team, [$startedWith]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame([$startedWith], $this->responseJson()['taskIds']);

        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/active-sprint/tasks', ['taskId' => $addedLater]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame($addedLater, $this->responseJson()['taskId']);
        self::assertTrue($this->responseJson()['addedAfterStart']);
    }

    public function testATaskIsBlockedAndUnblockedAndKeepsItsStatus(): void
    {
        [$team, $type] = $this->newTeamAndType('Blockage', 0);
        $project = $this->newProject('Blockage');
        $alice = $this->developer('alice@example.com', 'Alice', $team);
        $this->client->loginUser($alice);
        $taskId = $this->createTask($alice, $team, $type, $project);
        // Only a task of an active sprint can be blocked.
        $this->startSprint($team, [$taskId]);
        self::assertResponseStatusCodeSame(201);

        $this->client->request('POST', '/api/tasks/'.$taskId.'/assignees/me');
        self::assertResponseIsSuccessful();
        $this->client->jsonRequest('PUT', '/api/tasks/'.$taskId.'/status', ['status' => 'in_progress']);
        self::assertResponseIsSuccessful();

        $this->client->jsonRequest('POST', '/api/tasks/'.$taskId.'/block', ['comment' => 'Waiting for the design']);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->responseJson()['blocked']);

        $this->client->request('POST', '/api/tasks/'.$taskId.'/unblock');
        self::assertResponseIsSuccessful();
        self::assertFalse($this->responseJson()['blocked']);
        self::assertSame('in_progress', $this->responseJson()['status']);
        self::assertSame([$alice->getId()], array_column($this->responseJson()['assignees'], 'id'));
    }

    public function testASprintIsClosedAndNoLongerActive(): void
    {
        [$team, $type] = $this->newTeamAndType('Closing', 0);
        $project = $this->newProject('Closing');
        $alice = $this->developer('alice@example.com', 'Alice', $team);
        $this->client->loginUser($alice);
        $taskId = $this->createTask($alice, $team, $type, $project);

        $this->startSprint($team, [$taskId]);
        $sprintId = $this->responseJson()['id'];

        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/active-sprint/closing', [
            'tasks' => [['taskId' => $taskId, 'doneStoryPoints' => 0, 'remainingStoryPoints' => 1, 'comment' => 'Not finished, carried over']],
            'confirmed' => true,
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame($sprintId, $this->responseJson()['id']);
        self::assertIsString($this->responseJson()['endedAt']);

        // No active sprint is left in the team: a new closing is refused.
        $this->client->jsonRequest('GET', '/api/teams/'.$team->getId().'/active-sprint/closing');
        self::assertResponseStatusCodeSame(409);

        $this->client->jsonRequest('GET', '/api/sprints/'.$sprintId);
        self::assertResponseIsSuccessful();
    }

    public function testATaskTakesPartInSeveralSprints(): void
    {
        [$team, $type] = $this->newTeamAndType('Several sprints', 0);
        $project = $this->newProject('Several sprints');
        $alice = $this->developer('alice@example.com', 'Alice', $team);
        $this->client->loginUser($alice);
        $taskId = $this->createTask($alice, $team, $type, $project);

        $this->startSprint($team, [$taskId]);
        $firstSprintId = $this->responseJson()['id'];
        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/active-sprint/closing', [
            'tasks' => [['taskId' => $taskId, 'doneStoryPoints' => 0, 'remainingStoryPoints' => 1, 'comment' => 'Not finished, carried over']],
            'confirmed' => true,
        ]);
        self::assertResponseIsSuccessful();

        // The task was not finished: it goes into the next sprint of the team.
        $this->startSprint($team, [$taskId]);
        self::assertResponseStatusCodeSame(201);
        $secondSprintId = $this->responseJson()['id'];
        self::assertNotSame($firstSprintId, $secondSprintId);
        self::assertSame([$taskId], $this->responseJson()['taskIds']);
        self::assertSame(2, $this->responseJson()['number']);

        $this->client->jsonRequest('GET', '/api/tasks/'.$taskId);
        self::assertResponseIsSuccessful();
        self::assertSame('todo', $this->responseJson()['status']);
    }

    /**
     * Creates a task in the backlog as the logged-in developer.
     */
    private function createTask(Developer $creator, Team $team, TaskType $type, Project $project, string $title = 'Fix the login page'): int
    {
        $this->client->loginUser($creator);
        $this->client->jsonRequest('POST', '/api/tasks', [
            'title' => $title,
            'teamId' => $team->getId(),
            'typeId' => $type->getId(),
            'projectId' => $project->getId(),
            'dod' => $this->doc('Done when the page works.'),
        ]);
        self::assertResponseStatusCodeSame(201);

        return $this->responseJson()['id'];
    }

    /**
     * @param list<int> $taskIds
     */
    private function startSprint(Team $team, array $taskIds): void
    {
        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/sprints', [
            'tasks' => array_map(static fn (int $id): array => ['taskId' => $id, 'storyPoints' => null], $taskIds),
            'confirmMissingStoryPoints' => true,
        ]);
    }

    private function tokenFrom(Email $email): string
    {
        $uri = $_SERVER['DEFAULT_URI'] ?? $_ENV['DEFAULT_URI'] ?? getenv('DEFAULT_URI');
        self::assertIsString($uri);
        $prefix = rtrim($uri, '/').'/invitations/';

        $body = (string) $email->getTextBody().(string) $email->getHtmlBody();
        self::assertSame(
            1,
            preg_match('#'.preg_quote($prefix, '#').'([A-Za-z0-9_-]{43,})#', $body, $matches),
            \sprintf('The email must contain the link "%s<token>".', $prefix),
        );

        return $matches[1];
    }
}
