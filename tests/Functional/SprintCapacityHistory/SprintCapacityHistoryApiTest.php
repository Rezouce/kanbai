<?php

namespace App\Tests\Functional\SprintCapacityHistory;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 047: GET /api/teams/{id}/sprint-capacity-history, any authenticated developer
 * (App\Service\Sprint\SprintCapacityHistory behind it). Read only; archived teams included.
 *
 * - 200 {"team": {"id", "name", "archived"}, "sprints": [{"id", "number", "name", "startedAt",
 *   "endedAt", "doneStoryPoints", "notPlannedStoryPoints"}], "averageDoneStoryPoints": number|null}.
 *   "sprints": the four last closed sprints at most, most recently closed first; empty (and the
 *   average null) when the team has no closed sprint. Dates in RFC 3339 extended (UTC).
 * - Anonymous: 401. Unknown team: 404 {"error"}.
 */
final class SprintCapacityHistoryApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;
    private Developer $alice;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->register('alice@example.com', 'Alice');
    }

    public function testAnonymousAccessIsRejected(): void
    {
        $team = $this->newTeam();

        $this->client->request('GET', '/api/teams/'.$team->getId().'/sprint-capacity-history');

        self::assertResponseStatusCodeSame(401);
    }

    public function testAnUnknownTeamIsNotFound(): void
    {
        $this->loginAs('alice@example.com');

        self::assertArrayHasKey('error', $this->history(999999999));
        self::assertResponseStatusCodeSame(404);
    }

    public function testATeamWithoutClosedSprintHasAnEmptyHistory(): void
    {
        $team = $this->newTeam();
        $this->sprint($team, 1, null, [3.0]);
        $this->loginAs('alice@example.com');

        $body = $this->history($team->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['id' => $team->getId(), 'name' => $team->getName(), 'archived' => false], $body['team']);
        self::assertSame([], $body['sprints']);
        self::assertNull($body['averageDoneStoryPoints']);
    }

    public function testTheFourLastClosedSprintsAreReturned(): void
    {
        $team = $this->newTeam();
        $this->sprint($team, 1, '2026-09-01T10:00:00+00:00', [1.0]);
        $this->sprint($team, 2, '2026-09-15T10:00:00+00:00', [2.0], [9.0]);
        $this->sprint($team, 3, '2026-09-29T10:00:00+00:00', [3.0, 1.5]);
        $this->sprint($team, 4, '2026-10-13T10:00:00+00:00', [4.0]);
        $last = $this->sprint($team, 5, '2026-10-27T10:00:00+02:00', [5.0], [2.5]);
        $this->sprint($team, 6, null, [6.0]);
        $this->loginAs('alice@example.com');

        $body = $this->history($team->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertSame([5, 4, 3, 2], array_map(static fn (array $sprint): int => $sprint['number'], $body['sprints']));
        self::assertSame(
            [
                'id' => $last->getId(),
                'number' => 5,
                'name' => $last->getName(),
                'startedAt' => '2026-10-13T08:00:00.000+00:00',
                'endedAt' => '2026-10-27T08:00:00.000+00:00',
            ],
            array_intersect_key($body['sprints'][0], array_flip(['id', 'number', 'name', 'startedAt', 'endedAt'])),
        );
        self::assertEquals([5.0, 4.0, 4.5, 2.0], array_map(static fn (array $sprint): float => $sprint['doneStoryPoints'], $body['sprints']));
        self::assertEquals([2.5, 0.0, 0.0, 9.0], array_map(static fn (array $sprint): float => $sprint['notPlannedStoryPoints'], $body['sprints']));
        self::assertEqualsWithDelta(3.875, $body['averageDoneStoryPoints'], 1e-9);
    }

    public function testFewerThanFourSprintsAreAllReturned(): void
    {
        $team = $this->newTeam();
        $this->sprint($team, 1, '2026-10-01T10:00:00+00:00', [2.0]);
        $this->sprint($team, 2, '2026-10-15T10:00:00+00:00', [], [3.0]);
        $this->loginAs('alice@example.com');

        $body = $this->history($team->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertSame([2, 1], array_map(static fn (array $sprint): int => $sprint['number'], $body['sprints']));
        self::assertEquals(0, $body['sprints'][0]['doneStoryPoints']);
        self::assertEquals(3, $body['sprints'][0]['notPlannedStoryPoints']);
        self::assertEqualsWithDelta(1.0, $body['averageDoneStoryPoints'], 1e-9);
    }

    public function testAnArchivedTeamKeepsItsHistory(): void
    {
        $team = $this->newTeam();
        $this->sprint($team, 1, '2026-10-01T10:00:00+00:00', [2.0]);
        $team->archive();
        $this->entityManager()->flush();
        $this->loginAs('alice@example.com');

        $body = $this->history($team->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertTrue($body['team']['archived']);
        self::assertCount(1, $body['sprints']);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array<mixed>
     */
    private function history(int $teamId): array
    {
        $this->client->request('GET', '/api/teams/'.$teamId.'/sprint-capacity-history', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        return $this->responseJson();
    }

    private function newTeam(): Team
    {
        $em = $this->entityManager();
        $team = new Team('Capacity team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $em->persist($team);
        $em->flush();

        return $team;
    }

    /**
     * A sprint started 14 days before $endedAt (null: active, started yesterday), one planned
     * occurrence per $plannedDone value and one added during the sprint per $notPlannedDone value
     * (done story points recorded at closing).
     *
     * @param list<float> $plannedDone
     * @param list<float> $notPlannedDone
     */
    private function sprint(Team $team, int $number, ?string $endedAt, array $plannedDone, array $notPlannedDone = []): Sprint
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        self::assertNotNull($team);
        $type = new TaskType('Capacity type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $em->persist($type);
        $em->persist(new TeamTaskType($team, $type));

        $startedAt = null === $endedAt ? new \DateTimeImmutable('-1 day') : new \DateTimeImmutable($endedAt)->modify('-14 days');
        $sprint = new Sprint($team, $number, 'Sprint '.$number.' - '.$team->getName(), $startedAt);
        $em->persist($sprint);

        foreach ($plannedDone as $done) {
            $occurrence = SprintOccurrence::planned($sprint, $this->persistTask($team, $type), 8.0);
            $occurrence->recordClosing(TaskStatus::Done, $done, null, null);
            $em->persist($occurrence);
        }
        foreach ($notPlannedDone as $done) {
            $occurrence = SprintOccurrence::addedDuringSprint($sprint, $this->persistTask($team, $type));
            $occurrence->recordClosing(TaskStatus::Done, $done, null, null);
            $em->persist($occurrence);
        }

        if (null !== $endedAt) {
            $sprint->close(new \DateTimeImmutable($endedAt));
        }
        $em->flush();

        return $sprint;
    }

    private function persistTask(Team $team, TaskType $type): Task
    {
        $em = $this->entityManager();
        $project = new Project('Capacity project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $creator = $em->find(Developer::class, $this->alice->getId());
        $task = new Task('Capacity task', $project, $team, $type, $creator);
        $task->setStoryPoints(8.0);
        $em->persist($project);
        $em->persist($task);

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
