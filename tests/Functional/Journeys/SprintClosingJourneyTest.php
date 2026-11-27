<?php

namespace App\Tests\Functional\Journeys;

use App\Entity\Project;
use App\Entity\Team;
use App\Entity\TaskType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 101: the complete path of a sprint closing through the JSON API, as the backlog screen
 * chains it: capacity history at the start, first « Terminer sprint » (closing page), checks of
 * the entries, second « Terminer sprint » (closing for good), then the sprint is in the capacity
 * history and can be neither closed again nor reopened.
 */
final class SprintClosingJourneyTest extends WebTestCase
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

    public function testASprintIsPreparedForClosingCheckedThenClosedForGood(): void
    {
        [$team, $type] = $this->newTeamAndType('Closing journey', 0);
        $project = $this->newProject('Closing journey');
        $alice = $this->developer('alice@example.com', 'Alice', $team);
        $this->client->loginUser($alice);
        // A new task goes to the top of the backlog: the planned task is created last, so that it is
        // the top of the backlog (TASK 164: the start takes a prefix of the backlog).
        $outside = $this->createTask($team, $type, $project, 'Outside task', 3);
        $added = $this->createTask($team, $type, $project, 'Added task', 2);
        $planned = $this->createTask($team, $type, $project, 'Planned task', 5);

        // No closed sprint yet: the capacity history is empty (nothing is displayed).
        $this->client->jsonRequest('GET', '/api/teams/'.$team->getId().'/sprint-capacity-history');
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->responseJson()['sprints']);
        self::assertNull($this->responseJson()['averageDoneStoryPoints']);

        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/sprints', [
            'tasks' => [['taskId' => $planned, 'storyPoints' => 3]],
        ]);
        self::assertResponseStatusCodeSame(201);
        $sprintId = $this->responseJson()['id'];
        $sprintName = $this->responseJson()['name'];
        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/active-sprint/tasks', ['taskId' => $added]);
        self::assertResponseStatusCodeSame(201);

        // First click: the closing page lists only the tasks of the sprint, with their initial values.
        $this->client->jsonRequest('GET', '/api/teams/'.$team->getId().'/active-sprint/closing');
        self::assertResponseIsSuccessful();
        $closing = $this->responseJson();
        self::assertSame($sprintId, $closing['sprint']['id']);
        self::assertSame([$planned, $added], array_map(static fn (array $item): int => $item['task']['id'], $closing['items']));
        self::assertNotContains($outside, array_map(static fn (array $item): int => $item['task']['id'], $closing['items']));
        self::assertEquals(3, $closing['items'][0]['plannedStoryPoints']);
        self::assertEquals(5, $closing['items'][0]['initialTotalStoryPoints']);
        self::assertFalse($closing['items'][0]['addedAfterStart']);
        self::assertTrue($closing['items'][1]['addedAfterStart']);

        // Missing done story points are refused. The added task has no planned story points: its gap
        // with the initial total is expected, no comment is required for it.
        $this->validate($team, [
            ['taskId' => $planned, 'doneStoryPoints' => null, 'remainingStoryPoints' => 5],
            ['taskId' => $added, 'doneStoryPoints' => 1, 'remainingStoryPoints' => 4],
        ]);
        self::assertFalse($this->responseJson()['canClose']);
        self::assertContains('done_story_points_required', $this->responseJson()['items'][0]['violations']);
        self::assertTrue($this->responseJson()['items'][1]['storyPointsModified']);
        self::assertSame([], $this->responseJson()['items'][1]['violations']);

        // A refused page cannot be closed: the sprint stays active.
        $this->close($team, [
            ['taskId' => $planned, 'doneStoryPoints' => null, 'remainingStoryPoints' => 5],
            ['taskId' => $added, 'doneStoryPoints' => 1, 'remainingStoryPoints' => 4],
        ]);
        self::assertResponseStatusCodeSame(422);

        // 0 done instead of the 3 planned, at constant total, is a modification too (TASK 123).
        $this->validate($team, [
            ['taskId' => $planned, 'doneStoryPoints' => 0, 'remainingStoryPoints' => 5],
            ['taskId' => $added, 'doneStoryPoints' => 1, 'remainingStoryPoints' => 4, 'comment' => 'Harder than expected'],
        ]);
        self::assertFalse($this->responseJson()['canClose']);
        self::assertSame(['comment_required'], $this->responseJson()['items'][0]['violations']);

        // 0 done is accepted; both modifications are commented.
        $entries = [
            ['taskId' => $planned, 'doneStoryPoints' => 0, 'remainingStoryPoints' => 5, 'comment' => 'Not started'],
            ['taskId' => $added, 'doneStoryPoints' => 1, 'remainingStoryPoints' => 4, 'comment' => 'Harder than expected'],
        ];
        $this->validate($team, $entries);
        self::assertTrue($this->responseJson()['canClose']);

        // Second click: closed for good.
        $this->close($team, $entries);
        self::assertResponseIsSuccessful();
        self::assertSame($sprintId, $this->responseJson()['id']);
        self::assertSame($sprintName, $this->responseJson()['name']);
        self::assertIsString($this->responseJson()['endedAt']);

        // No active sprint any more: neither a new closing page nor a second closing.
        $this->client->jsonRequest('GET', '/api/teams/'.$team->getId().'/active-sprint/closing');
        self::assertResponseStatusCodeSame(409);
        $this->close($team, $entries);
        self::assertResponseStatusCodeSame(409);

        // Nothing reopens a closed sprint.
        foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
            $this->client->jsonRequest($method, '/api/sprints/'.$sprintId, ['endedAt' => null]);
            self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode(), $method);
        }
        $this->client->jsonRequest('GET', '/api/sprints/'.$sprintId);
        self::assertResponseIsSuccessful();
        self::assertIsString($this->responseJson()['endedAt']);

        // The closed sprint enters the capacity history, the Not planned volume apart.
        $this->client->jsonRequest('GET', '/api/teams/'.$team->getId().'/sprint-capacity-history');
        self::assertResponseIsSuccessful();
        $history = $this->responseJson()['sprints'];
        self::assertSame([$sprintId], array_column($history, 'id'));
        self::assertEquals(0, $history[0]['doneStoryPoints']);
        self::assertEquals(1, $history[0]['notPlannedStoryPoints']);

        // The modification comments are kept with the sprint.
        $this->client->jsonRequest('GET', '/api/sprints/'.$sprintId.'/closing-comments');
        self::assertResponseIsSuccessful();
        self::assertSame([$planned, $added], array_column($this->responseJson()['items'], 'taskId'));
    }

    private function createTask(Team $team, TaskType $type, Project $project, string $title, float $storyPoints): int
    {
        $this->client->jsonRequest('POST', '/api/tasks', [
            'title' => $title,
            'teamId' => $team->getId(),
            'typeId' => $type->getId(),
            'projectId' => $project->getId(),
            'storyPoints' => $storyPoints,
            'dod' => $this->doc('Done when it works.'),
        ]);
        self::assertResponseStatusCodeSame(201);

        return $this->responseJson()['id'];
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    private function validate(Team $team, array $entries): void
    {
        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/active-sprint/closing-validation', ['tasks' => $entries]);
        self::assertResponseIsSuccessful();
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    private function close(Team $team, array $entries): void
    {
        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/active-sprint/closing', ['tasks' => $entries, 'confirmed' => true]);
    }
}
