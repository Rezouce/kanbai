<?php

namespace App\Tests\Functional\SprintPreparation;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use App\Tests\Functional\TaskViewComparisonTrait;

/**
 * TASK 046: POST /api/teams/{id}/sprint-preparation, any authenticated developer
 * (App\Service\Sprint\SprintPreparation behind it). Read only.
 *
 * Body: {"boundTaskId": int, "planned": [{"taskId": int, "storyPoints": number|null}]}, "planned"
 * optional (the values already entered; a selected task without an entry is prefilled with its
 * estimate). Strictly typed: a string id or a string story points value is 422.
 *
 * - 200 {"team": {"id", "name", "archived"}, "items": [{"task": <task JSON of GET /api/tasks/{id}>,
 *   "estimatedStoryPoints", "plannedStoryPoints", "storyPointsRequired",
 *   "violation": null|"negative"|"missing"|"exceeds_estimate"}], "totalPlannedStoryPoints", "valid"}.
 *   Invalid planned values are still 200 (it is a preview step): "violation" per item and
 *   "valid": false.
 * - Anonymous: 401. Unknown team: 404 {"error"}. Archived team, bound not in the backlog, nothing
 *   selected: 422 {"error"}. Team with an active sprint: 409 {"error"}. Malformed body: 422.
 */
final class SprintPreparationApiTest extends WebTestCase
{
    use TaskViewComparisonTrait;

    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;
    private Developer $alice;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
    }

    public function testAnonymousPreparationIsRejected(): void
    {
        [$team, $ready] = $this->newTeam();
        $task = $this->persistTask($team, $ready, 0, 3.0);

        $this->prepare($team->getId(), ['boundTaskId' => $task->getId()]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheSelectedTasksArePrefilledWithTheirEstimate(): void
    {
        [$team, $ready, $notReady] = $this->newTeam();
        $first = $this->persistTask($team, $ready, 0, 3.0);
        $second = $this->persistTask($team, $ready, 1, 2.5);
        $this->persistTask($team, $notReady, 2, 1.0);
        $this->loginAs('bob@example.com');

        $body = $this->prepare($team->getId(), ['boundTaskId' => $second->getId()]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['id' => $team->getId(), 'name' => $team->getName(), 'archived' => false], $body['team']);
        self::assertSame([$first->getId(), $second->getId()], array_map(static fn (array $item): int => $item['task']['id'], $body['items']));
        self::assertEquals(3.0, $body['items'][0]['estimatedStoryPoints']);
        self::assertEquals(3.0, $body['items'][0]['plannedStoryPoints']);
        self::assertEquals(2.5, $body['items'][1]['plannedStoryPoints']);
        self::assertFalse($body['items'][0]['storyPointsRequired']);
        self::assertNull($body['items'][0]['violation']);
        self::assertEqualsWithDelta(5.5, $body['totalPlannedStoryPoints'], 1e-9);
        self::assertTrue($body['valid']);
    }

    public function testTheTaskOfAnItemIsTheTaskJson(): void
    {
        [$team, $ready] = $this->newTeam();
        $task = $this->persistTask($team, $ready, 0, 3.0);
        $this->loginAs('bob@example.com');

        $item = $this->prepare($team->getId(), ['boundTaskId' => $task->getId()])['items'][0];

        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);
        self::assertTaskViewSameAsDetail($item['task'], $this->responseJson());
    }

    public function testTheEnteredValuesAreKeptAndChecked(): void
    {
        [$team, $ready] = $this->newTeam(storyPointsRequired: true);
        $first = $this->persistTask($team, $ready, 0, 3.0);
        $second = $this->persistTask($team, $ready, 1, 5.0);
        $third = $this->persistTask($team, $ready, 2, 2.0);
        $fourth = $this->persistTask($team, $ready, 3, 2.0);
        $this->loginAs('bob@example.com');

        $body = $this->prepare($team->getId(), [
            'boundTaskId' => $fourth->getId(),
            'planned' => [
                ['taskId' => $first->getId(), 'storyPoints' => 2],
                ['taskId' => $second->getId(), 'storyPoints' => 5.5],
                ['taskId' => $third->getId(), 'storyPoints' => -1],
                ['taskId' => $fourth->getId(), 'storyPoints' => null],
            ],
        ]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            [null, 'exceeds_estimate', 'negative', 'missing'],
            array_map(static fn (array $item): ?string => $item['violation'], $body['items']),
        );
        self::assertEquals(2.0, $body['items'][0]['plannedStoryPoints']);
        self::assertEquals(5.5, $body['items'][1]['plannedStoryPoints']);
        self::assertEquals(5.0, $body['items'][1]['estimatedStoryPoints']);
        self::assertNull($body['items'][3]['plannedStoryPoints']);
        self::assertTrue($body['items'][3]['storyPointsRequired']);
        self::assertFalse($body['valid']);

        $this->entityManager()->clear();
        self::assertSame(5.0, $this->entityManager()->find(Task::class, $second->getId())?->getStoryPoints());
    }

    public function testAnEmptyValueIsAcceptedWhenTheRulesAllowIt(): void
    {
        [$team, $ready] = $this->newTeam(storyPointsRequired: false);
        $task = $this->persistTask($team, $ready, 0, 3.0);
        $this->loginAs('bob@example.com');

        $body = $this->prepare($team->getId(), [
            'boundTaskId' => $task->getId(),
            'planned' => [['taskId' => $task->getId(), 'storyPoints' => null]],
        ]);

        self::assertResponseStatusCodeSame(200);
        self::assertNull($body['items'][0]['plannedStoryPoints']);
        self::assertNull($body['items'][0]['violation']);
        self::assertTrue($body['valid']);
        self::assertEquals(0, $body['totalPlannedStoryPoints']);
    }

    public function testAMalformedBodyIsRefused(): void
    {
        [$team, $ready] = $this->newTeam();
        $task = $this->persistTask($team, $ready, 0, 3.0);
        $this->loginAs('bob@example.com');

        $this->prepare($team->getId(), []);
        self::assertResponseStatusCodeSame(422);

        $this->prepare($team->getId(), ['boundTaskId' => (string) $task->getId()]);
        self::assertResponseStatusCodeSame(422);

        $this->prepare($team->getId(), ['boundTaskId' => $task->getId(), 'planned' => [['taskId' => $task->getId(), 'storyPoints' => '2']]]);
        self::assertResponseStatusCodeSame(422);

        $this->prepare($team->getId(), ['boundTaskId' => $task->getId(), 'planned' => [['storyPoints' => 2]]]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testSelectionErrors(): void
    {
        [$team, $ready, $notReady] = $this->newTeam();
        $this->persistTask($team, $notReady, 0, 1.0);
        $bound = $this->persistTask($team, $ready, 1, 1.0);
        $this->loginAs('bob@example.com');

        self::assertArrayHasKey('error', $this->prepare($team->getId(), ['boundTaskId' => $bound->getId()]));
        self::assertResponseStatusCodeSame(422);

        self::assertArrayHasKey('error', $this->prepare(999999999, ['boundTaskId' => $bound->getId()]));
        self::assertResponseStatusCodeSame(404);

        // The kernel rebooted after the requests: the team is detached, reload it.
        $managedTeam = $this->entityManager()->find(Team::class, $team->getId());
        self::assertNotNull($managedTeam);
        $this->entityManager()->persist(new Sprint($managedTeam, 1, 'Sprint 1 - '.$managedTeam->getName(), new \DateTimeImmutable('-1 day')));
        $this->entityManager()->flush();
        self::assertArrayHasKey('error', $this->prepare($team->getId(), ['boundTaskId' => $bound->getId()]));
        self::assertResponseStatusCodeSame(409);
    }

    public function testAnArchivedTeamIsRefused(): void
    {
        [$team, $ready] = $this->newTeam();
        $task = $this->persistTask($team, $ready, 0, 1.0);
        $team->archive();
        $this->entityManager()->flush();
        $this->loginAs('bob@example.com');

        self::assertArrayHasKey('error', $this->prepare($team->getId(), ['boundTaskId' => $task->getId()]));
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
     * A team with a type always Ready for work and a type never ready (one approval required).
     *
     * @return array{Team, TaskType, TaskType}
     */
    private function newTeam(bool $storyPointsRequired = false): array
    {
        $team = new Team('Preparation team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $this->entityManager()->persist($team);

        return [$team, $this->newType($team, 0, $storyPointsRequired), $this->newType($team, 1, false)];
    }

    private function newType(Team $team, int $requiredApprovals, bool $storyPointsRequired): TaskType
    {
        $em = $this->entityManager();
        $type = new TaskType('Preparation type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $association->changeStoryPointsRequired($storyPointsRequired);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

        return $type;
    }

    private function persistTask(Team $team, TaskType $type, int $position, ?float $storyPoints): Task
    {
        $em = $this->entityManager();
        $project = new Project('Preparation project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $creator = $em->find(Developer::class, $this->alice->getId());
        $task = new Task('Preparation task '.$position, $project, $team, $type, $creator);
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
