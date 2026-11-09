<?php

namespace App\Tests\Functional\TaskHistory;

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
 * TASK 091: the archiving comment of a task (DELETE /api/tasks/{id} {"comment"}, TASK 034) is kept
 * in the history of the task, as an entry with its author and its date:
 *
 * GET /api/tasks/{id}/history -> "archive": {"archivedAt": RFC 3339 UTC with milliseconds,
 * "archivedBy": developer summary {"id", "name", ...} of the developer who archived it,
 * "comment": the deletion comment}; null while the task is not archived. The sprints of the
 * task stay in its history.
 *
 * An archived task no longer appears in the backlog (GET /api/teams/{id}/backlog) nor in the
 * Kanban (GET /api/teams/{id}/kanban) of its team.
 */
final class TaskArchiveHistoryApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';
    private const string DATE = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}\+00:00$/';

    private KernelBrowser $client;
    private string $suffix;
    private Developer $alice;
    private Developer $bob;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->register('alice@example.com', 'Alice');
        $this->bob = $this->register('bob@example.com', 'Bob');
    }

    public function testTheArchivingCommentAppearsInTheHistoryWithItsAuthorAndDate(): void
    {
        [$task] = $this->persistTeamWithTasks(1);
        $this->addToSprint([$task], number: 1, closed: true);
        $id = $task->getId();
        $this->loginAs('bob@example.com');

        $this->history($id);
        self::assertNull($this->responseJson()['archive'], 'No archive entry before the archiving.');

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$id, ['comment' => 'Abandoned after the review', 'confirmed' => true]);
        self::assertResponseStatusCodeSame(204);

        $body = $this->history($id);
        self::assertSame(['archivedAt', 'archivedBy', 'comment'], array_keys($body['archive']));
        self::assertSame('Abandoned after the review', $body['archive']['comment']);
        self::assertSame($this->bob->getId(), $body['archive']['archivedBy']['id']);
        self::assertSame('Bob', $body['archive']['archivedBy']['name']);
        self::assertMatchesRegularExpression(self::DATE, $body['archive']['archivedAt']);
        self::assertCount(1, $body['sprints'], 'The sprints of the task stay in its history.');
    }

    public function testAPhysicallyDeletedTaskHasNoHistoryAnymore(): void
    {
        [$task] = $this->persistTeamWithTasks(1);
        $id = $task->getId();
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$id, ['confirmed' => true]);
        self::assertResponseStatusCodeSame(204);

        $this->client->request('GET', '/api/tasks/'.$id.'/history');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAnArchivedTaskNoLongerAppearsInTheBacklogNorInTheKanban(): void
    {
        [$archived, $kept, $inProgress] = $this->persistTeamWithTasks(3);
        $this->addToSprint([$archived, $kept], number: 1, closed: true);
        $this->addToSprint([$inProgress], number: 2, closed: false);
        $teamId = $archived->getTeam()->getId();
        $archivedId = $archived->getId();
        $this->loginAs('bob@example.com');
        self::assertContains($archivedId, $this->backlogIds($teamId));

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$archivedId, ['comment' => 'Not needed anymore', 'confirmed' => true]);
        self::assertResponseStatusCodeSame(204);

        $backlog = $this->backlogIds($teamId);
        self::assertNotContains($archivedId, $backlog);
        self::assertContains($kept->getId(), $backlog);
        $kanban = $this->kanbanIds($teamId);
        self::assertNotContains($archivedId, $kanban);
        self::assertContains($inProgress->getId(), $kanban);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array<mixed>
     */
    private function history(?int $id): array
    {
        $this->client->request('GET', '/api/tasks/'.$id.'/history');
        self::assertResponseIsSuccessful();

        return $this->responseJson();
    }

    /**
     * @return list<int>
     */
    private function backlogIds(?int $teamId): array
    {
        $this->client->request('GET', '/api/teams/'.$teamId.'/backlog');
        self::assertResponseIsSuccessful();

        return array_column($this->responseJson()['items'], 'id');
    }

    /**
     * @return list<int>
     */
    private function kanbanIds(?int $teamId): array
    {
        $this->client->request('GET', '/api/teams/'.$teamId.'/kanban');
        self::assertResponseIsSuccessful();
        $ids = [];
        foreach ($this->responseJson()['columns'] as $column) {
            array_push($ids, ...array_column($column['items'], 'id'));
        }

        return $ids;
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

    /**
     * $count "To do" tasks created by Alice in a new team (own project and type).
     * Fixtures must be created before the first request (the kernel is rebooted between requests).
     *
     * @return list<Task>
     */
    private function persistTeamWithTasks(int $count): array
    {
        $entityManager = $this->entityManager();
        $unique = $this->suffix.' '.bin2hex(random_bytes(3));
        $project = new Project('Task 091 project '.$unique);
        $team = new Team('Task 091 team '.$unique);
        $type = new TaskType('Task 091 type '.$unique);
        $association = new TeamTaskType($team, $type);
        foreach ([$project, $team, $type, $association] as $entity) {
            $entityManager->persist($entity);
        }
        $tasks = [];
        for ($i = 1; $i <= $count; ++$i) {
            $task = new Task('Task 091 #'.$i, $project, $team, $type, $this->alice);
            $entityManager->persist($task);
            $tasks[] = $task;
        }
        $entityManager->flush();

        return $tasks;
    }

    /**
     * @param list<Task> $tasks
     */
    private function addToSprint(array $tasks, int $number, bool $closed): void
    {
        $entityManager = $this->entityManager();
        $sprint = new Sprint($tasks[0]->getTeam(), $number, 'Sprint '.$number.' - '.$this->suffix, new \DateTimeImmutable($closed ? '-4 weeks' : '-1 week'));
        $entityManager->persist($sprint);
        foreach ($tasks as $task) {
            $occurrence = SprintOccurrence::planned($sprint, $task, null);
            if ($closed) {
                $occurrence->recordClosing($task->getStatus(), 0.0, null);
            }
            $entityManager->persist($occurrence);
        }
        if ($closed) {
            $sprint->close(new \DateTimeImmutable('-2 weeks'));
        }
        $entityManager->flush();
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
