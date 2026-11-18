<?php

namespace App\Tests\Functional\Confirmations;

use App\Entity\Sprint;
use App\Entity\Team;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 071: confirmations required to start a sprint (POST /api/teams/{id}/sprints, TASK 049/050).
 *
 * - Tasks without story points, allowed by the team rules, need "confirmMissingStoryPoints": true.
 * - A capacity warning (planned story points deviating by more than 10 % from the average of the
 *   done story points of the closed sprints) needs "confirmCapacityWarning": true. The preparation
 *   step only reports it (canContinue false); the start itself must refuse it without the
 *   confirmation: 422 {"error"} and no sprint created.
 * - A refused start creates no sprint and changes no task.
 */
final class SprintStartConfirmationApiTest extends WebTestCase
{
    use ConfirmationFixtures;

    protected function setUp(): void
    {
        $this->bootConfirmationClient();
    }

    protected function tearDown(): void
    {
        $this->removeConfirmationTemporaryFiles();
        parent::tearDown();
    }

    public function testStartingWithTasksWithoutStoryPointsIsRefusedWithoutTheConfirmation(): void
    {
        [$team, $type] = $this->newTeam(storyPointsRequired: false);
        $alice = $this->register('alice@example.com', 'Alice');
        $estimated = $this->persistTask($team, $type, $alice, 3.0, 0);
        $unestimated = $this->persistTask($team, $type, $alice, null, 1);
        $before = [$this->snapshot($estimated), $this->snapshot($unestimated)];
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/sprints', [
            'tasks' => [
                ['taskId' => $estimated->getId(), 'storyPoints' => 3],
                ['taskId' => $unestimated->getId(), 'storyPoints' => null],
            ],
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertIsString($this->responseJson()['error'] ?? null);
        self::assertSame(0, $this->sprintCount($team));
        self::assertSame($before, [$this->snapshot($estimated), $this->snapshot($unestimated)]);
    }

    public function testStartingWithTheMissingStoryPointsConfirmationStartsTheSprint(): void
    {
        [$team, $type] = $this->newTeam(storyPointsRequired: false);
        $alice = $this->register('alice@example.com', 'Alice');
        $estimated = $this->persistTask($team, $type, $alice, 3.0, 0);
        $unestimated = $this->persistTask($team, $type, $alice, null, 1);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/sprints', [
            'tasks' => [
                ['taskId' => $estimated->getId(), 'storyPoints' => 3],
                ['taskId' => $unestimated->getId(), 'storyPoints' => null],
            ],
            'confirmMissingStoryPoints' => true,
        ]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $this->sprintCount($team));
    }

    public function testStartingWithACapacityWarningIsRefusedWithoutTheConfirmation(): void
    {
        [$team, $type] = $this->newTeam(storyPointsRequired: true);
        $alice = $this->register('alice@example.com', 'Alice');
        // Average of the done story points: 10. Planned below: 12, a deviation of 20 % (> 10 %).
        $this->closedSprintWithDone($team, $type, $alice, '2026-10-01T10:00:00+00:00', [10.0]);
        $first = $this->persistTask($team, $type, $alice, 6.0, 0);
        $second = $this->persistTask($team, $type, $alice, 6.0, 1);
        $before = [$this->snapshot($first), $this->snapshot($second)];
        $this->loginAs('alice@example.com');
        $sprintsBefore = $this->sprintCount($team);

        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/sprints', [
            'tasks' => [
                ['taskId' => $first->getId(), 'storyPoints' => 6],
                ['taskId' => $second->getId(), 'storyPoints' => 6],
            ],
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertIsString($this->responseJson()['error'] ?? null);
        self::assertSame($sprintsBefore, $this->sprintCount($team), 'No sprint is created.');
        self::assertSame($before, [$this->snapshot($first), $this->snapshot($second)]);
    }

    public function testStartingWithTheCapacityConfirmationStartsTheSprint(): void
    {
        [$team, $type] = $this->newTeam(storyPointsRequired: true);
        $alice = $this->register('alice@example.com', 'Alice');
        $this->closedSprintWithDone($team, $type, $alice, '2026-10-01T10:00:00+00:00', [10.0]);
        $first = $this->persistTask($team, $type, $alice, 6.0, 0);
        $second = $this->persistTask($team, $type, $alice, 6.0, 1);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/sprints', [
            'tasks' => [
                ['taskId' => $first->getId(), 'storyPoints' => 6],
                ['taskId' => $second->getId(), 'storyPoints' => 6],
            ],
            'confirmCapacityWarning' => true,
        ]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(2, $this->sprintCount($team), 'The closed history sprint and the started one.');
    }

    /**
     * TASK 192: a deviation of exactly 10 % is not a warning, even when the float computation
     * gives 0.10000000000000009 (average 8, planned 8.8): the start needs no confirmation.
     */
    public function testStartingAtExactlyTenPercentNeedsNoCapacityConfirmation(): void
    {
        [$team, $type] = $this->newTeam(storyPointsRequired: true);
        $alice = $this->register('alice@example.com', 'Alice');
        $this->closedSprintWithDone($team, $type, $alice, '2026-10-01T10:00:00+00:00', [8.0]);
        $task = $this->persistTask($team, $type, $alice, 8.8, 0);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/sprints', [
            'tasks' => [['taskId' => $task->getId(), 'storyPoints' => 8.8]],
        ]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(2, $this->sprintCount($team), 'The closed history sprint and the started one.');
    }

    private function sprintCount(Team $team): int
    {
        return $this->entityManager()->getRepository(Sprint::class)->count(['team' => $team->getId()]);
    }
}
