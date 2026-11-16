<?php

namespace App\Tests\Functional\TaskTypeScreens;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 084: journeys of the "Types" screen (/types), played through the API exactly as the
 * screen calls it (see frontend/src/views/TaskTypesView.spec.ts and TeamTaskTypes.spec.ts):
 *
 * - global list, creation and renaming by any developer (409/422 shown by the screen). Errors
 *   come in two shapes: business refusals {"error"} (403/404/409/422), and request validation
 *   failures of #[MapRequestPayload] as problem+json {"title", "detail", "violations":
 *   [{"propertyPath", "title"}]} (422, e.g. a name over 255 characters, negative approvals);
 * - per team: membership read with GET /api/teams/{id}/members, association and dissociation
 *   for members only (403 otherwise), rules edited by any developer, default rules 2 / true;
 * - dissociation: first DELETE without body (409 while tasks of the team use the type), then
 *   DELETE {"replacementTaskTypeId", "scope"} with the scope chosen by the user;
 * - global deletion: GET deletion-impact (task count, concerned teams with their task count,
 *   TASK 128) then DELETE
 *   {"replacementTaskTypeId"}.
 *
 * Decision on the arbitration point of TASK 084 (TASK 021 "the global deletion requires the type
 * to be dissociated from every team" vs TaskTypeGlobalDeletion removing the associations): TASK
 * 025 prevails. A deletion WITH a replacement dissociates the type implicitly from every team
 * (the replacement takes its place, default rules where it was missing); the screen announces it
 * in the confirmation dialog, fed by the "teams" of deletion-impact. A deletion WITHOUT a
 * replacement keeps the TASK 021 refusal (409 while associated or used).
 */
final class TaskTypeScreenJourneyTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testAnyDeveloperCreatesRenamesAndListsTypes(): void
    {
        $this->register('alice@example.com', 'Alice');
        $this->loginAs('alice@example.com');
        $name = 'Incident '.$this->suffix;

        $this->client->jsonRequest('POST', '/api/task-types', ['name' => $name]);
        self::assertResponseStatusCodeSame(201);
        $id = $this->responseJson()['id'];
        self::assertSame(['id' => $id, 'name' => $name], $this->responseJson());

        $this->client->jsonRequest('POST', '/api/task-types', ['name' => strtoupper($name)]);
        self::assertResponseStatusCodeSame(409);
        $this->assertErrorMessage();

        $this->client->jsonRequest('POST', '/api/task-types', ['name' => str_repeat('x', 256)]);
        self::assertResponseStatusCodeSame(422);
        $this->assertFirstViolationMessage();

        $renamed = 'Outage '.$this->suffix;
        $this->client->jsonRequest('PATCH', '/api/task-types/'.$id, ['name' => $renamed]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['id' => $id, 'name' => $renamed], $this->responseJson());

        $this->client->request('GET', '/api/task-types');
        self::assertResponseStatusCodeSame(200);
        self::assertContains(['id' => $id, 'name' => $renamed], $this->responseJson());
    }

    public function testAMemberAssociatesEditsTheRulesAndDissociatesWithAnExplicitReassignment(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core', $alice);
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->loginAs('alice@example.com');

        $this->client->request('GET', '/api/teams/'.$team->getId().'/members');
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$alice->getId()], array_column($this->responseJson(), 'id'));

        $this->client->request('PUT', $this->associationUri($team, $old));
        self::assertResponseStatusCodeSame(201);
        self::assertSame(
            ['taskType' => ['id' => $old->getId(), 'name' => $old->getName()], 'requiredApprovals' => 2, 'storyPointsRequired' => true],
            $this->responseJson(),
        );
        $this->client->request('PUT', $this->associationUri($team, $replacement));
        self::assertResponseStatusCodeSame(201);

        $this->client->jsonRequest('PATCH', $this->associationUri($team, $old), ['requiredApprovals' => -1, 'storyPointsRequired' => false]);
        self::assertResponseStatusCodeSame(422);
        $this->assertFirstViolationMessage();

        $this->client->jsonRequest('PATCH', $this->associationUri($team, $old), ['requiredApprovals' => 0, 'storyPointsRequired' => false]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(0, $this->responseJson()['requiredApprovals']);
        self::assertFalse($this->responseJson()['storyPointsRequired']);

        $todo = $this->persistTask($team, $old, $alice);
        $done = $this->persistTask($team, $old, $alice);
        $this->setTaskStatus($done, 'done');

        $this->client->request('DELETE', $this->associationUri($team, $old));
        self::assertResponseStatusCodeSame(409);
        $this->assertErrorMessage();
        self::assertSame($old->getId(), $this->typeIdOf($todo));

        $this->dissociate($team, $old, ['replacementTaskTypeId' => $replacement->getId(), 'scope' => 'unfinished']);
        self::assertResponseStatusCodeSame(204);
        self::assertSame($replacement->getId(), $this->typeIdOf($todo));
        self::assertSame($old->getId(), $this->typeIdOf($done));

        $this->client->request('GET', '/api/teams/'.$team->getId().'/task-types');
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$replacement->getId()], array_map(static fn (array $row): int => $row['taskType']['id'], $this->responseJson()));
    }

    public function testANonMemberEditsTheRulesButCannotAssociateNorDissociate(): void
    {
        $bob = $this->register('bob@example.com', 'Bob');
        $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core', $bob);
        $associated = $this->persistType('Associated');
        $other = $this->persistType('Other');
        $this->loginAs('bob@example.com');
        $this->client->request('PUT', $this->associationUri($team, $associated));
        self::assertResponseStatusCodeSame(201);
        $this->loginAs('alice@example.com');

        $this->client->request('GET', '/api/teams/'.$team->getId().'/members');
        self::assertSame([$bob->getId()], array_column($this->responseJson(), 'id'));

        $this->client->request('PUT', $this->associationUri($team, $other));
        self::assertResponseStatusCodeSame(403);
        $this->assertErrorMessage();

        $this->client->request('DELETE', $this->associationUri($team, $associated));
        self::assertResponseStatusCodeSame(403);
        $this->assertErrorMessage();

        $this->client->jsonRequest('PATCH', $this->associationUri($team, $associated), ['requiredApprovals' => 4, 'storyPointsRequired' => true]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(4, $this->responseJson()['requiredApprovals']);

        $this->client->request('GET', '/api/teams/'.$team->getId().'/task-types');
        self::assertSame([$associated->getId()], array_map(static fn (array $row): int => $row['taskType']['id'], $this->responseJson()));
    }

    public function testGlobalDeletionWarnsThenReassignsEveryTaskAndDissociatesImplicitly(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core', $alice);
        $platform = $this->persistTeam('Platform');
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $this->loginAs('alice@example.com');
        $this->client->request('PUT', $this->associationUri($core, $old));
        self::assertResponseStatusCodeSame(201);
        $this->managed($platform)->addMember($this->managed($alice));
        $this->entityManager()->flush();
        $this->client->request('PUT', $this->associationUri($platform, $old));
        self::assertResponseStatusCodeSame(201);
        $first = $this->persistTask($core, $old, $alice);
        $second = $this->persistTask($core, $old, $alice);
        $this->setTaskStatus($second, 'done');

        $this->client->request('GET', '/api/task-types/'.$old->getId().'/deletion-impact');
        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            'taskCount' => 2,
            'teams' => [
                ['id' => $core->getId(), 'name' => $core->getName(), 'archived' => false, 'associated' => true, 'taskCount' => 2],
                ['id' => $platform->getId(), 'name' => $platform->getName(), 'archived' => false, 'associated' => true, 'taskCount' => 0],
            ],
        ], $this->responseJson());

        // Without replacement: the TASK 021 refusal is kept.
        $this->client->jsonRequest('DELETE', '/api/task-types/'.$old->getId(), ['confirmed' => true]);
        self::assertResponseStatusCodeSame(409);
        $this->assertErrorMessage();

        $this->client->jsonRequest('DELETE', '/api/task-types/'.$old->getId(), ['replacementTaskTypeId' => $old->getId(), 'confirmed' => true]);
        self::assertResponseStatusCodeSame(422);
        $this->assertErrorMessage();

        $this->client->jsonRequest('DELETE', '/api/task-types/'.$old->getId(), ['replacementTaskTypeId' => $replacement->getId(), 'confirmed' => true]);
        self::assertResponseStatusCodeSame(204);

        self::assertSame($replacement->getId(), $this->typeIdOf($first));
        self::assertSame($replacement->getId(), $this->typeIdOf($second));
        foreach ([$core, $platform] as $team) {
            $this->client->request('GET', '/api/teams/'.$team->getId().'/task-types');
            self::assertSame(
                [['taskType' => ['id' => $replacement->getId(), 'name' => $replacement->getName()], 'requiredApprovals' => 2, 'storyPointsRequired' => true]],
                $this->responseJson(),
            );
        }
        $this->client->request('GET', '/api/task-types');
        self::assertNotContains($old->getId(), array_column($this->responseJson(), 'id'));
    }

    private function assertErrorMessage(): void
    {
        $error = $this->responseJson()['error'] ?? null;
        self::assertIsString($error);
        self::assertNotSame('', trim($error));
    }

    private function assertFirstViolationMessage(): void
    {
        $json = $this->responseJson();
        $title = $json['violations'][0]['title'] ?? null;
        self::assertIsString($title);
        self::assertNotSame('', trim($title));
    }

    private function associationUri(Team $team, TaskType $type): string
    {
        return '/api/teams/'.$team->getId().'/task-types/'.$type->getId();
    }

    /**
     * @param array<string, mixed> $body
     */
    private function dissociate(Team $team, TaskType $type, array $body): void
    {
        $this->client->request('DELETE', $this->associationUri($team, $type), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: json_encode((object) $body, \JSON_THROW_ON_ERROR));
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

    private function persistTeam(string $name, Developer ...$members): Team
    {
        $team = new Team($name.' '.$this->suffix);
        foreach ($members as $member) {
            $team->addMember($this->managed($member));
        }
        $this->entityManager()->persist($team);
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

    private function persistTask(Team $team, TaskType $type, Developer $creator): Task
    {
        $project = new Project('Project '.bin2hex(random_bytes(6)));
        $this->entityManager()->persist($project);
        $task = new Task('A task', $project, $this->managed($team), $this->managed($type), $this->managed($creator));
        $this->entityManager()->persist($task);
        $this->entityManager()->flush();

        return $task;
    }

    /** No status setter used by the screen: written in the database. */
    private function setTaskStatus(Task $task, string $status): void
    {
        $this->connection()->executeStatement('UPDATE task SET status = ? WHERE id = ?', [$status, $task->getId()]);
    }

    private function typeIdOf(Task $task): int
    {
        return (int) $this->connection()->fetchOne('SELECT type_id FROM task WHERE id = ?', [$task->getId()]);
    }

    /**
     * Requests may clear the entity manager: work on the managed copy.
     *
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function managed(object $entity): object
    {
        $entityManager = $this->entityManager();
        if ($entityManager->contains($entity)) {
            return $entity;
        }

        $managed = $entityManager->find($entity::class, $entity->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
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
