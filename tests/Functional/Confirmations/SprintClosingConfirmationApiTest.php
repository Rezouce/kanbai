<?php

namespace App\Tests\Functional\Confirmations;

use App\Entity\Sprint;
use App\Entity\Team;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 071: the backend checks of the closing of the active sprint
 * (POST /api/teams/{id}/active-sprint/closing).
 *
 * The closing has no separate confirmation parameter in the existing contract: the explicit
 * confirmation is the UI prompt, and the backend re-validates the closing. A closing refused by
 * the backend (a task that is not in the active sprint, no active sprint) leaves the sprint open
 * and the tasks unchanged.
 */
final class SprintClosingConfirmationApiTest extends WebTestCase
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

    public function testClosingWithATaskOutsideTheActiveSprintIsRefusedAndChangesNothing(): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $active = $this->persistSprint($team, 1);
        $inSprint = $this->persistTask($team, $type, $alice, 3.0, 0, sprint: $active);
        $backlog = $this->persistTask($team, $type, $alice, 2.0, 1);
        $before = [$this->snapshot($inSprint), $this->snapshot($backlog)];
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/active-sprint/closing', [
            'tasks' => [
                ['taskId' => $inSprint->getId(), 'doneStoryPoints' => 3.0, 'remainingStoryPoints' => 0.0, 'comment' => null],
                ['taskId' => $backlog->getId(), 'doneStoryPoints' => 2.0, 'remainingStoryPoints' => 0.0, 'comment' => null],
            ],
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertIsString($this->responseJson()['error'] ?? null);
        self::assertNull($this->activeSprintEndedAt($team), 'The sprint stays active.');
        self::assertSame($before, [$this->snapshot($inSprint), $this->snapshot($backlog)]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function noActiveSprint(): iterable
    {
        yield 'never sprinted' => ['none'];
        yield 'only a closed sprint' => ['closed'];
    }

    #[DataProvider('noActiveSprint')]
    public function testClosingWithoutAnActiveSprintIsRefusedAndChangesNothing(string $state): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($team, $type, $alice, 3.0, 0);
        if ('closed' === $state) {
            $this->persistSprint($team, 1, closed: true);
        }
        $before = $this->snapshot($task);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/active-sprint/closing', [
            'tasks' => [['taskId' => $task->getId(), 'doneStoryPoints' => 3.0, 'remainingStoryPoints' => 0.0, 'comment' => null]],
        ]);

        self::assertResponseStatusCodeSame(409);
        self::assertIsString($this->responseJson()['error'] ?? null);
        self::assertSame($before, $this->snapshot($task));
    }

    /**
     * The end date of the active sprint of $team, null while it is open.
     */
    private function activeSprintEndedAt(Team $team): ?\DateTimeImmutable
    {
        $this->entityManager()->clear();
        $active = $this->entityManager()->getRepository(Sprint::class)->findOneBy(['team' => $team->getId(), 'endedAt' => null]);
        self::assertInstanceOf(Sprint::class, $active);

        return $active->getEndedAt();
    }
}
