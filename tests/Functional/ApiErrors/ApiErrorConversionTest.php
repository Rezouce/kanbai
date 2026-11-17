<?php

namespace App\Tests\Functional\ApiErrors;

use App\Entity\Developer;
use App\Entity\Project;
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
 * TASK 183: errors converted into the documented JSON answers (docs/api.md, Conventions).
 *
 * - Archived task (read only): PATCH /api/tasks/{id}, POST /api/tasks/{id}/team, POST and DELETE
 *   /api/tasks/{id}/approval answer 409 {"error", "code": "task_archived"}, like the other writes.
 * - Framework errors of POST /api/invitations, POST /api/password-resets and
 *   POST /api/password-resets/{token} (422 of #[MapRequestPayload]) are JSON even when the client
 *   does not send "Accept: application/json" (the test browser sends text/html by default).
 * - An invalid boolean in the query string (#[MapQueryString]: GET /api/teams, GET /api/projects,
 *   GET /api/teams/{id}/backlog) answers 422, not 404.
 */
final class ApiErrorConversionTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ---------------------------------------------------------------- point 3: code task_archived

    public function testEditingAnArchivedTaskAnswersTheTaskArchivedCode(): void
    {
        [$task] = $this->archivedTask();

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Renamed']);

        $this->assertArchivedRefusal();
    }

    public function testMovingAnArchivedTaskToAnotherTeamAnswersTheTaskArchivedCode(): void
    {
        [$task, $otherTeam] = $this->archivedTask();

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/team', ['teamId' => $otherTeam->getId()]);

        $this->assertArchivedRefusal();
    }

    public function testApprovingAnArchivedTaskAnswersTheTaskArchivedCode(): void
    {
        [$task] = $this->archivedTask();

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/approval');

        $this->assertArchivedRefusal();
    }

    public function testWithdrawingAnApprovalOfAnArchivedTaskAnswersTheTaskArchivedCode(): void
    {
        [$task] = $this->archivedTask();

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$task->getId().'/approval');

        $this->assertArchivedRefusal();
    }

    // ---------------------------------------------------------------- point 4: JSON without Accept

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function payloadRoutes(): iterable
    {
        yield 'invitation' => ['/api/invitations', '{"email": "not-an-email"}', true];
        yield 'password reset request' => ['/api/password-resets', '{"email": "not-an-email"}', false];
        yield 'password reset' => ['/api/password-resets/sometoken', '{"password": "short"}', false];
    }

    #[DataProvider('payloadRoutes')]
    public function testAnInvalidPayloadAnswersJsonWithoutAnAcceptHeader(string $uri, string $body, bool $authenticated): void
    {
        if ($authenticated) {
            $this->loginAs($this->register('alice'));
        }

        $this->client->request('POST', $uri, server: ['CONTENT_TYPE' => 'application/json'], content: $body);

        self::assertResponseStatusCodeSame(422, (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('json', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertIsArray(json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    // ---------------------------------------------------------------- point 5: 422 on query strings

    public function testAnInvalidBooleanInTheTeamListQueryAnswers422(): void
    {
        $this->loginAs($this->register('alice'));

        $this->client->jsonRequest('GET', '/api/teams?includeArchived=foo');

        self::assertResponseStatusCodeSame(422);
    }

    public function testAnInvalidBooleanInTheProjectListQueryAnswers422(): void
    {
        $this->loginAs($this->register('alice'));

        $this->client->jsonRequest('GET', '/api/projects?includeArchived=foo');

        self::assertResponseStatusCodeSame(422);
    }

    public function testAnInvalidBooleanInTheBacklogQueryAnswers422(): void
    {
        $this->loginAs($this->register('alice'));
        $team = new Team('Task 183 backlog '.$this->suffix);
        $this->entityManager()->persist($team);
        $this->entityManager()->flush();

        $this->client->jsonRequest('GET', '/api/teams/'.$team->getId().'/backlog?includeDone=maybe');

        self::assertResponseStatusCodeSame(422);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * An archived task created by Alice, approved by Bob, who is logged in; plus another active
     * team associated with its type.
     *
     * @return array{Task, Team}
     */
    private function archivedTask(): array
    {
        $alice = $this->register('alice');
        $bob = $this->register('bob');

        $em = $this->entityManager();
        $project = new Project('Task 183 project '.$this->suffix);
        $team = new Team('Task 183 team '.$this->suffix);
        $otherTeam = new Team('Task 183 other team '.$this->suffix);
        $type = new TaskType('Task 183 type '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $otherAssociation = new TeamTaskType($otherTeam, $type);
        $task = new Task('Archived task', $project, $team, $type, $alice);
        $task->setBacklogPosition(0);
        foreach ([$project, $team, $otherTeam, $type, $association, $otherAssociation, $task] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $task->approve($bob);
        $em->flush();
        $em->getConnection()->executeStatement('UPDATE task SET archived_at = NOW() WHERE id = ?', [$task->getId()]);
        $em->clear();

        $this->loginAs($bob);

        return [$task, $otherTeam];
    }

    private function assertArchivedRefusal(): void
    {
        self::assertResponseStatusCodeSame(409, (string) $this->client->getResponse()->getContent());
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertIsString($json['error'] ?? null);
        self::assertSame('task_archived', $json['code'] ?? null);
    }

    private function register(string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($name.'-'.$this->suffix.'@example.com', ucfirst($name), self::PASSWORD);
    }

    private function loginAs(Developer $developer): void
    {
        $this->client->jsonRequest('POST', '/api/login', ['email' => $developer->getEmail(), 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
