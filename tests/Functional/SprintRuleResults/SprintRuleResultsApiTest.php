<?php

namespace App\Tests\Functional\SprintRuleResults;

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
 * TASK 138: the API returns the results of the sprint rules computed by the server
 * (App\Domain\Sprint\CapacityDeviation, App\Domain\Sprint\SprintStartRule), so that the frontend
 * only displays them: no rule is coded both in PHP and in TypeScript.
 *
 * Contract added to the responses:
 * - POST /api/teams/{id}/sprint-preparation, "capacity" becomes exactly
 *   {"averageDoneStoryPoints": number|null, "deviation": number|null,
 *    "deviationPercent": int|null, "thresholdPercent": int, "warning": bool, "confirmed": bool}.
 *   deviationPercent = round(deviation * 100) (PHP round(), half away from zero), null when the
 *   deviation is null; thresholdPercent = CapacityDeviation::THRESHOLD in percent (10), shown by
 *   the warning message ("s'écarte de plus de 10 %").
 * - POST /api/teams/{id}/sprint-start-validation gains "capacity": exactly
 *   {"plannedStoryPoints": number, "averageDoneStoryPoints": number|null, "deviation": number|null,
 *    "deviationPercent": int|null, "thresholdPercent": int, "warning": bool}: the capacity check
 *   (App\Service\Sprint\SprintCapacityCheck) of the planned total of the tasks sent (null = 0,
 *   App\Domain\Sprint\PlannedStoryPoints::total(), the same total as the real start of
 *   App\Service\Sprint\SprintStart), with no confirmation involved (the validation has no
 *   confirmCapacityWarning: it never changes "canStart").
 * - The start violations stay those of TASK 049 ("items[].violation", "missingStoryPoints",
 *   "excludedTaskIds"): the frontend shows them instead of applying SprintStartRule itself (the
 *   cases the frontend rule tests used to cover are checked here through the API).
 */
final class SprintRuleResultsApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private const array CAPACITY_KEYS = ['averageDoneStoryPoints', 'deviation', 'deviationPercent', 'thresholdPercent', 'warning', 'confirmed'];
    private const array VALIDATION_CAPACITY_KEYS = ['plannedStoryPoints', 'averageDoneStoryPoints', 'deviation', 'deviationPercent', 'thresholdPercent', 'warning'];

    private KernelBrowser $client;
    private string $suffix;
    private Developer $alice;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->register('alice@example.com', 'Alice');
    }

    // ------------------------------------------------------------ preparation

    public function testThePreparationReturnsTheDeviationInPercentAndTheThreshold(): void
    {
        $team = $this->newTeam();
        $type = $this->newType($team, false);
        $this->closedSprint($team, 1, '2026-10-01T10:00:00+00:00', [10.0]);
        $first = $this->persistTask($team, $type, 0, 6.0);
        $second = $this->persistTask($team, $type, 1, 6.0);
        $this->loginAs('alice@example.com');

        // 12 against 10: 20 %.
        $body = $this->prepare($team->getId(), ['boundTaskId' => $second->getId()]);

        self::assertResponseStatusCodeSame(200);
        self::assertEqualsCanonicalizing(self::CAPACITY_KEYS, array_keys($body['capacity']));
        self::assertEqualsWithDelta(10.0, $body['capacity']['averageDoneStoryPoints'], 1e-9);
        self::assertEqualsWithDelta(0.2, $body['capacity']['deviation'], 1e-9);
        self::assertSame(20, $body['capacity']['deviationPercent']);
        self::assertSame(10, $body['capacity']['thresholdPercent']);
        self::assertTrue($body['capacity']['warning']);
        self::assertFalse($body['capacity']['confirmed']);

        // The values entered are used: 6 + 5 = 11 against 10, exactly 10 %, no warning.
        $body = $this->prepare($team->getId(), [
            'boundTaskId' => $second->getId(),
            'planned' => [['taskId' => $first->getId(), 'storyPoints' => 6], ['taskId' => $second->getId(), 'storyPoints' => 5]],
        ]);

        self::assertSame(10, $body['capacity']['deviationPercent']);
        self::assertSame(10, $body['capacity']['thresholdPercent']);
        self::assertFalse($body['capacity']['warning']);
        self::assertTrue($body['canContinue']);
    }

    public function testThePreparationRoundsTheDeviationPercentHalfUp(): void
    {
        $team = $this->newTeam();
        $type = $this->newType($team, false);
        $this->closedSprint($team, 1, '2026-10-01T10:00:00+00:00', [8.0]);
        $task = $this->persistTask($team, $type, 0, 20.0);
        $this->loginAs('alice@example.com');

        $percentFor = function (float $planned) use ($team, $task): int {
            $body = $this->prepare($team->getId(), ['boundTaskId' => $task->getId(), 'planned' => [['taskId' => $task->getId(), 'storyPoints' => $planned]]]);
            self::assertResponseStatusCodeSame(200);
            self::assertIsInt($body['capacity']['deviationPercent']);

            return $body['capacity']['deviationPercent'];
        };

        // 9 against 8: 12.5 % -> 13; 7 against 8: 12.5 % -> 13 (under-planning).
        self::assertSame(13, $percentFor(9.0));
        self::assertSame(13, $percentFor(7.0));
        // 10.5 against 8: 31.25 % -> 31; 13 against 8: 62.5 % -> 63; 8 against 8: 0.
        self::assertSame(31, $percentFor(10.5));
        self::assertSame(63, $percentFor(13.0));
        self::assertSame(0, $percentFor(8.0));
    }

    public function testThePreparationHasNoDeviationPercentWithoutUsableAverage(): void
    {
        $team = $this->newTeam();
        $type = $this->newType($team, false);
        $task = $this->persistTask($team, $type, 0, 30.0);
        $this->loginAs('alice@example.com');

        $body = $this->prepare($team->getId(), ['boundTaskId' => $task->getId()]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            'averageDoneStoryPoints' => null,
            'deviation' => null,
            'deviationPercent' => null,
            'thresholdPercent' => 10,
            'warning' => false,
            'confirmed' => false,
        ], $body['capacity']);

        // A zero average: no deviation either.
        $this->closedSprint($team, 1, '2026-10-01T10:00:00+00:00', [0.0], [5.0]);
        $body = $this->prepare($team->getId(), ['boundTaskId' => $task->getId()]);

        self::assertEquals(0, $body['capacity']['averageDoneStoryPoints']);
        self::assertNull($body['capacity']['deviation']);
        self::assertNull($body['capacity']['deviationPercent']);
        self::assertSame(10, $body['capacity']['thresholdPercent']);
        self::assertFalse($body['capacity']['warning']);
    }

    // ------------------------------------------------------------- validation

    public function testTheStartValidationReturnsTheCapacityCheckOfThePlannedTotal(): void
    {
        $team = $this->newTeam();
        $type = $this->newType($team, false);
        $this->closedSprint($team, 1, '2026-10-01T10:00:00+00:00', [20.0]);
        $first = $this->persistTask($team, $type, 0, 6.0);
        $second = $this->persistTask($team, $type, 1, 5.0);
        $third = $this->persistTask($team, $type, 2, null);
        $this->loginAs('alice@example.com');

        // 6 + 5 + (null = 0) = 11 against 20: 45 %.
        $body = $this->validate($team->getId(), ['tasks' => [
            ['taskId' => $first->getId(), 'storyPoints' => 6],
            ['taskId' => $second->getId(), 'storyPoints' => 5],
            ['taskId' => $third->getId(), 'storyPoints' => null],
        ], 'confirmMissingStoryPoints' => true]);

        self::assertResponseStatusCodeSame(200);
        self::assertArrayHasKey('capacity', $body);
        self::assertEqualsCanonicalizing(self::VALIDATION_CAPACITY_KEYS, array_keys($body['capacity']));
        self::assertEqualsWithDelta(11.0, $body['capacity']['plannedStoryPoints'], 1e-9);
        self::assertEqualsWithDelta(20.0, $body['capacity']['averageDoneStoryPoints'], 1e-9);
        self::assertEqualsWithDelta(0.45, $body['capacity']['deviation'], 1e-9);
        self::assertSame(45, $body['capacity']['deviationPercent']);
        self::assertSame(10, $body['capacity']['thresholdPercent']);
        self::assertTrue($body['capacity']['warning']);
        // The capacity warning is confirmed at the real start only: it never blocks the validation.
        self::assertTrue($body['canStart']);
    }

    public function testTheStartValidationCapacityFollowsTheThreshold(): void
    {
        $team = $this->newTeam();
        $type = $this->newType($team, false);
        $this->closedSprint($team, 1, '2026-10-01T10:00:00+00:00', [10.0]);
        $first = $this->persistTask($team, $type, 0, 6.0);
        $second = $this->persistTask($team, $type, 1, 6.0);
        $this->loginAs('alice@example.com');

        // 6 + 5 = 11 against 10: exactly 10 %, no warning.
        $body = $this->validate($team->getId(), ['tasks' => [
            ['taskId' => $first->getId(), 'storyPoints' => 6],
            ['taskId' => $second->getId(), 'storyPoints' => 5],
        ]]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(10, $body['capacity']['deviationPercent']);
        self::assertFalse($body['capacity']['warning']);

        // 6 + 5.5 = 11.5 against 10: 15 %, warning.
        $body = $this->validate($team->getId(), ['tasks' => [
            ['taskId' => $first->getId(), 'storyPoints' => 6],
            ['taskId' => $second->getId(), 'storyPoints' => 5.5],
        ]]);

        self::assertSame(15, $body['capacity']['deviationPercent']);
        self::assertTrue($body['capacity']['warning']);
    }

    public function testTheStartValidationCapacityWithoutClosedSprint(): void
    {
        $team = $this->newTeam();
        $type = $this->newType($team, false);
        $task = $this->persistTask($team, $type, 0, 3.0);
        $this->loginAs('alice@example.com');

        $body = $this->validate($team->getId(), ['tasks' => [['taskId' => $task->getId(), 'storyPoints' => 3]]]);

        self::assertResponseStatusCodeSame(200);
        self::assertEqualsCanonicalizing(self::VALIDATION_CAPACITY_KEYS, array_keys($body['capacity']));
        self::assertEqualsWithDelta(3.0, $body['capacity']['plannedStoryPoints'], 1e-9);
        self::assertNull($body['capacity']['averageDoneStoryPoints']);
        self::assertNull($body['capacity']['deviation']);
        self::assertNull($body['capacity']['deviationPercent']);
        self::assertSame(10, $body['capacity']['thresholdPercent']);
        self::assertFalse($body['capacity']['warning']);
    }

    /**
     * The cases of the former frontend mirror (startValidation.ts, TASK 049), now read from the
     * API: violation order, missing story points (an estimate or a planned value null; 0 is a
     * value) and the allowed missing story points warning.
     */
    public function testTheStartViolationsAreComputedByTheServer(): void
    {
        $team = $this->newTeam();
        $required = $this->newType($team, true);
        $optional = $this->newType($team, false);
        $notReadyAndMissing = $this->persistTask($team, $required, 0, null);
        $plannedEmpty = $this->persistTask($team, $required, 1, 5.0);
        $unestimated = $this->persistTask($team, $required, 2, null);
        $zeroes = $this->persistTask($team, $required, 3, 0.0);
        $allowed = $this->persistTask($team, $optional, 4, null);
        $complete = $this->persistTask($team, $optional, 5, 5.0);
        $this->block($notReadyAndMissing);
        $this->loginAs('alice@example.com');

        $body = $this->validate($team->getId(), ['tasks' => [
            ['taskId' => $notReadyAndMissing->getId(), 'storyPoints' => null],
            ['taskId' => $plannedEmpty->getId(), 'storyPoints' => null],
            ['taskId' => $unestimated->getId(), 'storyPoints' => 0],
            ['taskId' => $zeroes->getId(), 'storyPoints' => 0],
            ['taskId' => $allowed->getId(), 'storyPoints' => null],
            ['taskId' => $complete->getId(), 'storyPoints' => 3],
        ], 'confirmMissingStoryPoints' => true]);

        self::assertResponseStatusCodeSame(200);
        $byId = [];
        foreach ($body['items'] as $item) {
            $byId[$item['task']['id']] = $item;
        }
        // Not Ready for work comes first, even with missing required story points.
        self::assertSame('not_ready_for_work', $byId[$notReadyAndMissing->getId()]['violation']);
        self::assertSame('missing_required_story_points', $byId[$plannedEmpty->getId()]['violation']);
        self::assertSame('missing_required_story_points', $byId[$unestimated->getId()]['violation']);
        self::assertNull($byId[$zeroes->getId()]['violation']);
        self::assertFalse($byId[$zeroes->getId()]['missingStoryPoints']);
        self::assertNull($byId[$allowed->getId()]['violation']);
        self::assertTrue($byId[$allowed->getId()]['missingStoryPoints']);
        self::assertNull($byId[$complete->getId()]['violation']);
        self::assertFalse($byId[$complete->getId()]['missingStoryPoints']);

        self::assertSame(
            [$plannedEmpty->getId(), $unestimated->getId()],
            $body['excludedTaskIds'],
        );
        // TASK 163: a task not Ready for work refuses the start, the others are excluded from it.
        self::assertSame([$notReadyAndMissing->getId()], $body['refusedTaskIds']);
        // Only the tasks whose missing story points are allowed warn.
        self::assertSame(['warning' => true, 'taskIds' => [$allowed->getId()], 'confirmed' => true], $body['missingStoryPoints']);
        self::assertFalse($body['canStart']);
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
     * @param array<string, mixed> $payload
     *
     * @return array<mixed>
     */
    private function validate(int $teamId, array $payload): array
    {
        $this->client->jsonRequest('POST', '/api/teams/'.$teamId.'/sprint-start-validation', $payload);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        return $this->responseJson();
    }

    private function newTeam(): Team
    {
        $em = $this->entityManager();
        $team = new Team('Rule team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $em->persist($team);
        $em->flush();

        return $team;
    }

    /** A type of the team, without required approvals (Ready for work unless blocked). */
    private function newType(Team $team, bool $storyPointsRequired): TaskType
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        self::assertNotNull($team);
        $type = new TaskType('Rule type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired($storyPointsRequired);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

        return $type;
    }

    /**
     * A sprint closed at $endedAt (started 14 days before), one planned occurrence per
     * $plannedDone value and one added during the sprint per $notPlannedDone value. Their tasks
     * are at the bottom of the backlog, after any selection bound, and never sent to the
     * validation.
     *
     * @param list<float> $plannedDone
     * @param list<float> $notPlannedDone
     */
    private function closedSprint(Team $team, int $number, string $endedAt, array $plannedDone, array $notPlannedDone = []): void
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        self::assertNotNull($team);
        $type = new TaskType('Rule history type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $em->persist($type);
        $em->persist(new TeamTaskType($team, $type));
        // persistTask() reloads the type by id: it must be flushed first.
        $em->flush();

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
        $team = $em->find(Team::class, $team->getId());
        $type = $em->find(TaskType::class, $type->getId());
        $creator = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($team);
        self::assertNotNull($type);
        self::assertNotNull($creator);
        $project = new Project('Rule project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task('Rule task '.$position, $project, $team, $type, $creator);
        $task->setBacklogPosition($position);
        $task->setStoryPoints($storyPoints);
        $em->persist($project);
        $em->persist($task);
        $em->flush();

        return $task;
    }

    private function block(Task $task): void
    {
        $em = $this->entityManager();
        $task = $em->find(Task::class, $task->getId());
        $developer = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($task);
        self::assertNotNull($developer);
        $em->persist($task->block($developer, 'Waiting for something'));
        $em->flush();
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
