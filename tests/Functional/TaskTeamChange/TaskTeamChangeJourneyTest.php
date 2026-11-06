<?php

namespace App\Tests\Functional\TaskTeamChange;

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
 * TASK 090: the team change journey of the task detail page, through the requests the SPA sends.
 *
 * The page reads GET /api/tasks/{id} ("actions.changeTeam"), offers the active teams
 * (GET /api/teams) other than the current one, and the types associated with the chosen team
 * (GET /api/teams/{id}/task-types) when the current type is not; it then sends
 * POST /api/tasks/{id}/team {"teamId", "typeId"?}.
 * - A backlog task changes team: same project, the chosen type, first in the new team backlog
 *   (GET /api/teams/{id}/backlog), gone from the old one.
 * - A task in an active sprint: "actions.changeTeam" is false and the change is refused (409).
 */
final class TaskTeamChangeJourneyTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testABacklogTaskChangesTeamFromTheDetailAndIsFirstInTheNewBacklog(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $legacy = $this->persistArchivedTeam('Legacy');
        $feature = $this->persistType('Feature');
        $story = $this->persistType('Story');
        $this->associate($core, $feature);
        $this->associate($legacy, $feature);
        // Platform does not accept Feature, the current type: a type of Platform must be chosen.
        $this->associate($platform, $story);
        $project = new Project('Journey '.$this->suffix);
        $task = $this->persistTask($project, $core, $feature, $alice, 2);
        $coreOther = $this->persistTask($project, $core, $feature, $alice, 5);
        $platformFirst = $this->persistTask($project, $platform, $story, $alice, 4);
        $this->loginAs('alice@example.com');

        // The detail offers the action.
        $detail = $this->get('/api/tasks/'.$task->getId());
        self::assertTrue($detail['actions']['changeTeam']);

        // The dialog offers the active teams.
        $teamIds = array_column($this->get('/api/teams'), 'id');
        self::assertContains($platform->getId(), $teamIds);
        self::assertNotContains($legacy->getId(), $teamIds);

        // The current type is not associated with Platform: its types are offered.
        $typeIds = array_column(array_column($this->get('/api/teams/'.$platform->getId().'/task-types'), 'taskType'), 'id');
        self::assertSame([$story->getId()], $typeIds);
        self::assertNotContains($feature->getId(), $typeIds);

        // Without a type, the change is refused.
        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/team', ['teamId' => $platform->getId()]);
        self::assertResponseStatusCodeSame(422);
        self::assertIsString($this->json()['error'] ?? null);

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/team', ['teamId' => $platform->getId(), 'typeId' => $story->getId()]);
        self::assertResponseStatusCodeSame(200);
        $moved = $this->json();
        self::assertSame(['id' => $platform->getId(), 'name' => $platform->getName()], $moved['team']);
        self::assertSame($story->getId(), $moved['type']['id']);
        self::assertSame($project->getId(), $moved['project']['id']);

        // The detail page shows the new team, the project is unchanged.
        $detail = $this->get('/api/tasks/'.$task->getId());
        self::assertSame($platform->getId(), $detail['team']['id']);
        self::assertSame($story->getId(), $detail['type']['id']);
        self::assertSame($project->getId(), $detail['project']['id']);

        // The task left the Core backlog and is first in the Platform backlog.
        $coreBacklog = array_column($this->get('/api/teams/'.$core->getId().'/backlog')['items'], 'id');
        self::assertSame([$coreOther->getId()], $coreBacklog);
        $platformBacklog = array_column($this->get('/api/teams/'.$platform->getId().'/backlog')['items'], 'id');
        self::assertSame([$task->getId(), $platformFirst->getId()], $platformBacklog);
    }

    public function testATaskKeepingItsTypeChangesTeamWithoutChoosingOne(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $feature = $this->persistType('Feature');
        $this->associate($core, $feature);
        $this->associate($platform, $feature);
        $project = new Project('Journey '.$this->suffix);
        $task = $this->persistTask($project, $core, $feature, $alice, 0);
        $platformFirst = $this->persistTask($project, $platform, $feature, $alice, 0);
        $this->loginAs('alice@example.com');

        $typeIds = array_column(array_column($this->get('/api/teams/'.$platform->getId().'/task-types'), 'taskType'), 'id');
        self::assertContains($feature->getId(), $typeIds);

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/team', ['teamId' => $platform->getId()]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($feature->getId(), $this->json()['type']['id']);

        self::assertSame([], $this->get('/api/teams/'.$core->getId().'/backlog')['items']);
        $platformBacklog = array_column($this->get('/api/teams/'.$platform->getId().'/backlog')['items'], 'id');
        self::assertSame([$task->getId(), $platformFirst->getId()], $platformBacklog);
        self::assertSame($project->getId(), $this->get('/api/tasks/'.$task->getId())['project']['id']);
    }

    public function testATaskInAnActiveSprintOffersNoTeamChangeAndTheChangeIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $feature = $this->persistType('Feature');
        $this->associate($core, $feature);
        $this->associate($platform, $feature);
        $project = new Project('Journey '.$this->suffix);
        $task = $this->persistTask($project, $core, $feature, $alice, 3);
        $sprint = new Sprint($this->entityManager()->find(Team::class, $core->getId()), 1, 'Sprint 1 '.$this->suffix);
        $this->entityManager()->persist($sprint);
        $this->entityManager()->persist(SprintOccurrence::planned($sprint, $task, null));
        $this->entityManager()->flush();
        $this->loginAs('alice@example.com');

        self::assertFalse($this->get('/api/tasks/'.$task->getId())['actions']['changeTeam']);

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/team', ['teamId' => $platform->getId()]);
        self::assertResponseStatusCodeSame(409);
        self::assertIsString($this->json()['error'] ?? null);

        $detail = $this->get('/api/tasks/'.$task->getId());
        self::assertSame($core->getId(), $detail['team']['id']);
        self::assertSame(3, $detail['backlogPosition']);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array<mixed>
     */
    private function get(string $url): array
    {
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(200, $url);

        return $this->json();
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

    private function persistTeam(string $name): Team
    {
        $team = new Team($name.' '.$this->suffix);
        $this->entityManager()->persist($team);
        $this->entityManager()->flush();

        return $team;
    }

    private function persistArchivedTeam(string $name): Team
    {
        $team = $this->persistTeam($name);
        $sprint = new Sprint($team, 1, 'Sprint 1 - '.$name.' '.$this->suffix);
        $this->entityManager()->persist($sprint);
        $this->entityManager()->flush();
        $sprint->close();
        $team->archive();
        $this->entityManager()->flush();

        return $team;
    }

    private function persistType(string $name): TaskType
    {
        $type = new TaskType($name.' '.$this->suffix);
        $this->entityManager()->persist($type);
        $this->entityManager()->flush();

        return $type;
    }

    private function associate(Team $team, TaskType $type): void
    {
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $this->entityManager()->persist($association);
        $this->entityManager()->flush();
    }

    private function persistTask(Project $project, Team $team, TaskType $type, Developer $creator, int $position): Task
    {
        $em = $this->entityManager();
        $managedCreator = $em->contains($creator) ? $creator : $em->find(Developer::class, $creator->getId());
        self::assertNotNull($managedCreator);
        $task = new Task('Task '.bin2hex(random_bytes(3)), $project, $team, $type, $managedCreator);
        $task->setBacklogPosition($position);
        $em->persist($project);
        $em->persist($task);
        $em->flush();

        return $task;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return array<mixed>
     */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
