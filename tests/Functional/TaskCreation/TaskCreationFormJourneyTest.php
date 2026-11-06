<?php

namespace App\Tests\Functional\TaskCreation;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 085: the journey of the task creation form of the backlog, through the API it calls.
 *
 * - The form lists the active teams (GET /api/teams), the types associated with the chosen
 *   team (GET /api/teams/{id}/task-types), the projects (GET /api/projects?q=), then sends
 *   POST /api/tasks; the backlog (GET /api/teams/{id}/backlog) then lists the new task first,
 *   with the status "todo" and no assignee.
 * - Errors are placed under the fields of the form:
 *   - request validation (#[MapRequestPayload]): 422 problem+json, violations[].propertyPath
 *     names the property (title, teamId, typeId, storyPoints);
 *   - domain refusals: 422 {"error", "field"}, "field" naming the field of the form: "title",
 *     "project" (none / both / unknown / archived / blank name), "team" (unknown / archived),
 *     "type" (unknown / deleted / not associated with the team), "storyPoints".
 */
final class TaskCreationFormJourneyTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testCreationJourneyFromTheBacklogForm(): void
    {
        $alice = $this->register('alice-'.$this->suffix.'@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $feature = $this->persistType('Feature');
        $spike = $this->persistType('Spike');
        $this->persistAssociation($core, $feature);
        $this->persistAssociation($platform, $spike);
        $existing = $this->persistTask('Existing top task', $core, $feature, $alice, 0);
        $this->loginAs($alice->getEmail());

        // Teams offered by the form: the active ones.
        $this->client->request('GET', '/api/teams');
        self::assertResponseIsSuccessful();
        $teamIds = array_column($this->responseJson(), 'id');
        self::assertContains($core->getId(), $teamIds);
        self::assertContains($platform->getId(), $teamIds);

        // Types offered for Core: only those associated with Core.
        $this->client->request('GET', '/api/teams/'.$core->getId().'/task-types');
        self::assertResponseIsSuccessful();
        $typeIds = array_map(static fn (array $association): int => $association['taskType']['id'], $this->responseJson());
        self::assertSame([$feature->getId()], $typeIds);

        // A new project name typed in the autocomplete: no suggestion, created with the task.
        $projectName = 'Mobile app '.$this->suffix;
        $this->client->request('GET', '/api/projects?q='.rawurlencode($projectName));
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->responseJson());

        $this->client->jsonRequest('POST', '/api/tasks', [
            'title' => '  Fix login  ',
            'teamId' => $core->getId(),
            'typeId' => $feature->getId(),
            'projectName' => $projectName,
            'description' => null,
            'dod' => null,
            'storyPoints' => 1.5,
        ]);

        self::assertResponseStatusCodeSame(201);
        $task = $this->responseJson();
        self::assertSame('Fix login', $task['title']);
        self::assertSame('todo', $task['status']);
        self::assertSame([], $task['assignees']);
        self::assertNull($task['description']);
        self::assertNull($task['dod']);
        self::assertEqualsWithDelta(1.5, $task['storyPoints'], 0.000001);
        self::assertSame($projectName, $task['project']['name']);

        $this->client->request('GET', '/api/teams/'.$core->getId().'/backlog');
        self::assertResponseIsSuccessful();
        $items = $this->responseJson()['items'];
        self::assertSame([$task['id'], $existing->getId()], array_column($items, 'id'));
        self::assertSame('todo', $items[0]['status']);
        self::assertSame([], $items[0]['assignees']);

        // The project now exists for the autocomplete.
        $this->client->request('GET', '/api/projects?q='.rawurlencode($projectName));
        self::assertSame([$projectName], array_column($this->responseJson(), 'name'));
    }

    public function testAnExistingProjectChosenInTheAutocompleteIsReused(): void
    {
        $alice = $this->register('alice-'.$this->suffix.'@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $feature = $this->persistType('Feature');
        $this->persistAssociation($core, $feature);
        $project = $this->persistProject('Website');
        $this->loginAs($alice->getEmail());

        $this->client->request('GET', '/api/projects?q='.rawurlencode('website '.$this->suffix));
        self::assertSame([$project->getId()], array_column($this->responseJson(), 'id'));

        $this->client->jsonRequest('POST', '/api/tasks', [
            'title' => 'Fix login', 'teamId' => $core->getId(), 'typeId' => $feature->getId(), 'projectName' => $project->getName(),
        ]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(['id' => $project->getId(), 'name' => $project->getName()], $this->responseJson()['project']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function domainRefusals(): iterable
    {
        yield 'no project' => ['no project', 'project'];
        yield 'both project id and name' => ['both projects', 'project'];
        yield 'unknown project id' => ['unknown project', 'project'];
        yield 'archived project id' => ['archived project id', 'project'];
        yield 'archived project name' => ['archived project name', 'project'];
        yield 'unknown team' => ['unknown team', 'team'];
        yield 'archived team' => ['archived team', 'team'];
        yield 'unknown type' => ['unknown type', 'type'];
        yield 'deleted type' => ['deleted type', 'type'];
        yield 'type not associated with the team' => ['type not associated', 'type'];
    }

    #[DataProvider('domainRefusals')]
    public function testDomainRefusalsNameTheFieldOfTheForm(string $case, string $expectedField): void
    {
        $alice = $this->register('alice-'.$this->suffix.'@example.com', 'Alice');
        $team = 'archived team' === $case ? $this->persistArchivedTeam('Legacy') : $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        if ('type not associated' !== $case) {
            $this->persistAssociation($team, $type);
        }
        if ('deleted type' === $case) {
            $this->managedType($type)->markAsDeleted();
            $this->entityManager()->flush();
        }
        $project = $this->persistProject('Website');
        $archived = $this->persistProject('Legacy site', archived: true);
        $this->loginAs($alice->getEmail());

        $payload = ['title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId()];
        switch ($case) {
            case 'no project':
                unset($payload['projectId']);
                break;
            case 'both projects':
                $payload['projectName'] = 'Another '.$this->suffix;
                break;
            case 'unknown project':
                $payload['projectId'] = 999999999;
                break;
            case 'archived project id':
                $payload['projectId'] = $archived->getId();
                break;
            case 'archived project name':
                unset($payload['projectId']);
                $payload['projectName'] = mb_strtolower($archived->getName());
                break;
            case 'unknown team':
                $payload['teamId'] = 999999999;
                break;
            case 'unknown type':
                $payload['typeId'] = 999999999;
                break;
        }

        $this->client->jsonRequest('POST', '/api/tasks', $payload);

        self::assertResponseStatusCodeSame(422);
        $json = $this->responseJson();
        self::assertIsString($json['error'] ?? null);
        self::assertNotSame('', $json['error']);
        self::assertSame($expectedField, $json['field'] ?? null);
        self::assertSame(0, $this->countTasksOfProject($project));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function requestViolations(): iterable
    {
        yield 'blank title' => [['title' => '   '], 'title'];
        yield 'title too long' => [['title' => str_repeat('a', 256)], 'title'];
        yield 'missing team' => [['teamId' => null], 'teamId'];
        yield 'missing type' => [['typeId' => null], 'typeId'];
        yield 'negative story points' => [['storyPoints' => -0.5], 'storyPoints'];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('requestViolations')]
    public function testRequestViolationsNameTheProperty(array $overrides, string $propertyPath): void
    {
        $alice = $this->register('alice-'.$this->suffix.'@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type);
        $project = $this->persistProject('Website');
        $this->loginAs($alice->getEmail());

        $this->client->jsonRequest('POST', '/api/tasks', $overrides + [
            'title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId(),
        ]);

        self::assertResponseStatusCodeSame(422);
        $violations = $this->responseJson()['violations'] ?? null;
        self::assertIsArray($violations);
        self::assertContains($propertyPath, array_column($violations, 'propertyPath'));
        self::assertSame(0, $this->countTasksOfProject($project));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array<mixed>
     */
    private function responseJson(): array
    {
        $json = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($json);

        return $json;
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
        $sprint = new Sprint($team, 1, 'Sprint 1 - '.$team->getName());
        $this->entityManager()->persist($sprint);
        $this->entityManager()->flush();
        $sprint->close();
        $team->archive();
        $this->entityManager()->flush();

        return $team;
    }

    private function persistProject(string $name, bool $archived = false): Project
    {
        $project = new Project($name.' '.$this->suffix);
        if ($archived) {
            $project->archive();
        }
        $this->entityManager()->persist($project);
        $this->entityManager()->flush();

        return $project;
    }

    private function persistType(string $name): TaskType
    {
        $type = new TaskType($name.' '.$this->suffix);
        $this->entityManager()->persist($type);
        $this->entityManager()->flush();

        return $type;
    }

    private function persistAssociation(Team $team, TaskType $type): void
    {
        $association = new TeamTaskType($team, $this->managedType($type));
        $association->changeRequiredApprovals(0);
        $this->entityManager()->persist($association);
        $this->entityManager()->flush();
    }

    private function persistTask(string $title, Team $team, TaskType $type, Developer $creator, int $position): Task
    {
        $project = new Project('Project '.bin2hex(random_bytes(6)));
        $managedCreator = $this->entityManager()->find(Developer::class, $creator->getId());
        self::assertNotNull($managedCreator);
        $task = new Task($title, $project, $team, $this->managedType($type), $managedCreator);
        $task->setBacklogPosition($position);
        $this->entityManager()->persist($project);
        $this->entityManager()->persist($task);
        $this->entityManager()->flush();

        return $task;
    }

    private function managedType(TaskType $type): TaskType
    {
        if ($this->entityManager()->contains($type)) {
            return $type;
        }
        $managed = $this->entityManager()->find(TaskType::class, $type->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function countTasksOfProject(Project $project): int
    {
        return (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM task WHERE project_id = ?', [$project->getId()]);
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
