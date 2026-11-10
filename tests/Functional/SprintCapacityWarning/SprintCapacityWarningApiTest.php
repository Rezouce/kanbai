<?php

namespace App\Tests\Functional\SprintCapacityWarning;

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
 * TASK 048: capacity warning on POST /api/teams/{id}/sprint-preparation (TASK 046).
 *
 * The planned total of the new sprint ("totalPlannedStoryPoints") is compared to the
 * historical capacity of the team: "averageDoneStoryPoints" of TASK 047 (mean done story points
 * of the tasks planned at start of the four last closed sprints, Not planned excluded), with
 * App\Domain\Sprint\CapacityDeviation.
 *
 * - Request: optional "confirmCapacityWarning" (strict bool, default false; a string is a 422).
 * - Response adds "capacity": {"averageDoneStoryPoints": number|null, "deviation": number|null,
 *   "deviationPercent": int|null, "thresholdPercent": int (TASK 138), "warning": bool,
 *   "confirmed": bool} and "canContinue": bool.
 *   deviation = abs(planned - average) / average, null when the average is null or 0;
 *   warning = deviation strictly above 0.1; confirmed = the request's confirmCapacityWarning;
 *   canContinue = "valid" and (no warning or confirmed).
 */
final class SprintCapacityWarningApiTest extends WebTestCase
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

    public function testNoClosedSprintMeansNoWarning(): void
    {
        [$team, $ready] = $this->newTeam();
        $task = $this->persistTask($team, $ready, 0, 30.0);
        $this->loginAs('alice@example.com');

        $body = $this->prepare($team->getId(), ['boundTaskId' => $task->getId()]);

        self::assertResponseStatusCodeSame(200);
        // TASK 138: deviationPercent and thresholdPercent added (SprintRuleResultsApiTest).
        self::assertSame(['averageDoneStoryPoints' => null, 'deviation' => null, 'deviationPercent' => null, 'thresholdPercent' => 10, 'warning' => false, 'confirmed' => false], $body['capacity']);
        self::assertTrue($body['canContinue']);
    }

    public function testAZeroAverageDisablesTheWarning(): void
    {
        [$team, $ready] = $this->newTeam();
        $this->closedSprint($team, 1, '2026-10-01T10:00:00+00:00', [0.0], [5.0]);
        $task = $this->persistTask($team, $ready, 0, 30.0);
        $this->loginAs('alice@example.com');

        $body = $this->prepare($team->getId(), ['boundTaskId' => $task->getId()]);

        self::assertResponseStatusCodeSame(200);
        self::assertEquals(0, $body['capacity']['averageDoneStoryPoints']);
        self::assertNull($body['capacity']['deviation']);
        self::assertFalse($body['capacity']['warning']);
        self::assertTrue($body['canContinue']);
    }

    public function testTheAverageUsesTheFourLastSprintsWithoutNotPlanned(): void
    {
        [$team, $ready] = $this->newTeam();
        $this->closedSprint($team, 1, '2026-09-01T10:00:00+00:00', [100.0]);
        $this->closedSprint($team, 2, '2026-09-15T10:00:00+00:00', [8.0], [40.0]);
        $this->closedSprint($team, 3, '2026-09-29T10:00:00+00:00', [6.0, 4.0]);
        $this->closedSprint($team, 4, '2026-10-13T10:00:00+00:00', [12.0]);
        $this->closedSprint($team, 5, '2026-10-27T10:00:00+00:00', [10.0], [20.0]);
        // Average 10.0; planned 11.0: deviation exactly 10 %, no warning.
        $task = $this->persistTask($team, $ready, 0, 11.0);
        $this->loginAs('alice@example.com');

        $body = $this->prepare($team->getId(), ['boundTaskId' => $task->getId()]);

        self::assertResponseStatusCodeSame(200);
        self::assertEqualsWithDelta(10.0, $body['capacity']['averageDoneStoryPoints'], 1e-9);
        self::assertEqualsWithDelta(0.1, $body['capacity']['deviation'], 1e-9);
        self::assertFalse($body['capacity']['warning']);
        self::assertTrue($body['canContinue']);
    }

    public function testADeviationAboveTenPercentWarnsAndRequiresConfirmation(): void
    {
        [$team, $ready] = $this->newTeam();
        $this->closedSprint($team, 1, '2026-10-01T10:00:00+00:00', [10.0]);
        $first = $this->persistTask($team, $ready, 0, 6.0);
        $second = $this->persistTask($team, $ready, 1, 6.0);
        $this->loginAs('alice@example.com');

        $body = $this->prepare($team->getId(), ['boundTaskId' => $second->getId()]);

        self::assertResponseStatusCodeSame(200);
        self::assertEqualsWithDelta(12.0, $body['totalPlannedStoryPoints'], 1e-9);
        self::assertEqualsWithDelta(0.2, $body['capacity']['deviation'], 1e-9);
        self::assertTrue($body['capacity']['warning']);
        self::assertFalse($body['capacity']['confirmed']);
        self::assertTrue($body['valid']);
        self::assertFalse($body['canContinue']);

        $body = $this->prepare($team->getId(), ['boundTaskId' => $second->getId(), 'confirmCapacityWarning' => true]);

        self::assertResponseStatusCodeSame(200);
        self::assertTrue($body['capacity']['warning']);
        self::assertTrue($body['capacity']['confirmed']);
        self::assertTrue($body['canContinue']);

        // Under-planning warns too; the planned values entered are used, not the estimates.
        $body = $this->prepare($team->getId(), [
            'boundTaskId' => $second->getId(),
            'planned' => [['taskId' => $first->getId(), 'storyPoints' => 4], ['taskId' => $second->getId(), 'storyPoints' => 4]],
        ]);

        self::assertEqualsWithDelta(0.2, $body['capacity']['deviation'], 1e-9);
        self::assertTrue($body['capacity']['warning']);
        self::assertFalse($body['canContinue']);
    }

    public function testAConfirmationDoesNotOverrideInvalidValues(): void
    {
        [$team, $ready] = $this->newTeam();
        $this->closedSprint($team, 1, '2026-10-01T10:00:00+00:00', [10.0]);
        $task = $this->persistTask($team, $ready, 0, 3.0);
        $this->loginAs('alice@example.com');

        $body = $this->prepare($team->getId(), [
            'boundTaskId' => $task->getId(),
            'planned' => [['taskId' => $task->getId(), 'storyPoints' => -1]],
            'confirmCapacityWarning' => true,
        ]);

        self::assertResponseStatusCodeSame(200);
        self::assertFalse($body['valid']);
        self::assertFalse($body['canContinue']);
    }

    public function testAMalformedConfirmationIsRefused(): void
    {
        [$team, $ready] = $this->newTeam();
        $task = $this->persistTask($team, $ready, 0, 3.0);
        $this->loginAs('alice@example.com');

        $this->prepare($team->getId(), ['boundTaskId' => $task->getId(), 'confirmCapacityWarning' => 'yes']);

        self::assertResponseStatusCodeSame(422);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<mixed>
     */
    private function prepare(int $teamId, array $payload): array
    {
        $this->client->jsonRequest('POST', '/api/teams/'.$teamId.'/sprint-preparation', $payload);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        return $this->responseJson();
    }

    /**
     * A team with a type always Ready for work.
     *
     * @return array{Team, TaskType}
     */
    private function newTeam(): array
    {
        $em = $this->entityManager();
        $team = new Team('Warning team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Warning type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired(false);
        $em->persist($team);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

        return [$team, $type];
    }

    /**
     * A sprint closed at $endedAt (started 14 days before), one planned occurrence per
     * $plannedDone value and one added during the sprint per $notPlannedDone value. Their tasks
     * are at the bottom of the backlog, after any selection bound.
     *
     * @param list<float> $plannedDone
     * @param list<float> $notPlannedDone
     */
    private function closedSprint(Team $team, int $number, string $endedAt, array $plannedDone, array $notPlannedDone = []): void
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        self::assertNotNull($team);
        $type = new TaskType('Warning history type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $em->persist($type);
        $em->persist(new TeamTaskType($team, $type));

        $sprint = new Sprint($team, $number, 'Sprint '.$number.' - '.$team->getName(), new \DateTimeImmutable($endedAt)->modify('-14 days'));
        $em->persist($sprint);

        foreach ($plannedDone as $done) {
            $occurrence = SprintOccurrence::planned($sprint, $this->persistTask($team, $type, 1000, 8.0), 8.0);
            $occurrence->recordClosing(TaskStatus::Done, $done, null);
            $em->persist($occurrence);
        }
        foreach ($notPlannedDone as $done) {
            $occurrence = SprintOccurrence::addedDuringSprint($sprint, $this->persistTask($team, $type, 1000, 8.0));
            $occurrence->recordClosing(TaskStatus::Done, $done, null);
            $em->persist($occurrence);
        }

        $sprint->close(new \DateTimeImmutable($endedAt));
        $em->flush();
    }

    private function persistTask(Team $team, TaskType $type, int $position, ?float $storyPoints): Task
    {
        $em = $this->entityManager();
        $project = new Project('Warning project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $creator = $em->find(Developer::class, $this->alice->getId());
        $task = new Task('Warning task', $project, $team, $type, $creator);
        $task->setBacklogPosition($position);
        $task->setStoryPoints($storyPoints);
        $em->persist($project);
        $em->persist($task);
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
