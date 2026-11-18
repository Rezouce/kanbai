<?php

namespace App\Tests\Functional\TaskUnblocking;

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
use App\Service\Sprint\SprintClosing;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 194: "replace_first" puts the caller IN PLACE of the first assignee (decision recorded in
 * Kanbai.md §15): assignees [A, B, C], unblocking "replace_first" by D -> [D, B, C], in the
 * unblocking response, in the task detail, in the stored order, and in the assignees frozen on the
 * sprint occurrence at the closing of the sprint (TASK 156, meeting report).
 *
 * A following "replace_first" by another non-assignee therefore replaces D again, not B.
 */
final class UnblockReplaceFirstPositionApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testTheReplacingDeveloperTakesThePlaceOfTheFirstAssigneeUpToTheSprintClosing(): void
    {
        $alice = $this->register('alice', 'Alice');
        $bob = $this->register('bob', 'Bob');
        $carol = $this->register('carol', 'Carol');
        $dave = $this->register('dave', 'Dave');
        [$team, $sprint, $task] = $this->blockedTaskInActiveSprint($alice, [$alice, $bob, $carol]);
        $expected = [$dave->getId(), $bob->getId(), $carol->getId()];

        $this->loginAs('dave');
        $this->client->request(
            'POST',
            '/api/tasks/'.$task->getId().'/unblock',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"assignment":"replace_first"}',
        );

        self::assertResponseStatusCodeSame(200);
        $json = $this->responseJson();
        self::assertFalse($json['blocked']);
        self::assertSame($expected, array_column($json['assignees'], 'id'));

        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);
        self::assertSame($expected, array_column($this->responseJson()['assignees'], 'id'));
        self::assertSame($expected, $this->storedAssigneeIds($task));

        $this->close($team, $task, $alice);

        $occurrence = $this->entityManager()->getRepository(SprintOccurrence::class)->findOneBy(['sprint' => $sprint->getId(), 'task' => $task->getId()]);
        self::assertNotNull($occurrence);
        self::assertSame($expected, $occurrence->getAssigneeIdsAtClosing());

        $this->client->request('GET', '/api/sprints/'.$sprint->getId().'/meeting-report');
        self::assertResponseIsSuccessful();
        $rows = $this->responseJson()['rows'];
        self::assertCount(1, $rows);
        self::assertSame($expected, array_column($rows[0]['assignees'], 'id'));
    }

    public function testAFollowingReplacementReplacesTheReplacingDeveloperAndKeepsTheOthers(): void
    {
        $alice = $this->register('alice', 'Alice');
        $bob = $this->register('bob', 'Bob');
        $carol = $this->register('carol', 'Carol');
        $dave = $this->register('dave', 'Dave');
        $erin = $this->register('erin', 'Erin');
        [, , $task] = $this->blockedTaskInActiveSprint($alice, [$alice, $bob, $carol]);

        $this->loginAs('dave');
        $this->unblockReplacingFirst($task);
        self::assertSame([$dave->getId(), $bob->getId(), $carol->getId()], $this->storedAssigneeIds($task));

        $this->block($task, $alice);
        $this->loginAs('erin');
        $json = $this->unblockReplacingFirst($task);

        self::assertSame([$erin->getId(), $bob->getId(), $carol->getId()], array_column($json['assignees'], 'id'));
        self::assertSame([$erin->getId(), $bob->getId(), $carol->getId()], $this->storedAssigneeIds($task));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array<mixed>
     */
    private function unblockReplacingFirst(Task $task): array
    {
        $this->client->request(
            'POST',
            '/api/tasks/'.$task->getId().'/unblock',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"assignment":"replace_first"}',
        );
        self::assertResponseStatusCodeSame(200);

        return $this->responseJson();
    }

    /**
     * A task In Progress (5 story points, 4 planned) of a new team, planned in the active sprint of
     * that team, with the given assignees (in that order), blocked by $creator.
     *
     * @param list<Developer> $assignees
     *
     * @return array{Team, Sprint, Task}
     */
    private function blockedTaskInActiveSprint(Developer $creator, array $assignees): array
    {
        $em = $this->entityManager();
        $creator = $this->managed($creator);
        $team = new Team('Unblock team '.$this->suffix);
        $type = new TaskType('Unblock type '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired(false);
        $project = new Project('Unblock project '.$this->suffix);
        $sprint = new Sprint($team, 1, 'Sprint 1 - '.$team->getName(), new \DateTimeImmutable('-5 days'));
        $task = new Task('Wait for the vendor', $project, $team, $type, $creator);
        $task->setStoryPoints(5.0);
        $task->moveToStatus(TaskStatus::InProgress);
        foreach ($assignees as $assignee) {
            $task->assign($this->managed($assignee));
        }
        foreach ([$team, $type, $association, $project, $sprint, $task] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $em->persist(SprintOccurrence::planned($sprint, $task, 4.0));
        $task->block($creator, 'Waiting for the vendor');
        $em->flush();
        $em->clear();

        return [$team, $sprint, $task];
    }

    private function block(Task $task, Developer $blocker): void
    {
        $em = $this->entityManager();
        $em->clear();
        $managed = $em->find(Task::class, $task->getId());
        self::assertNotNull($managed);
        $managed->block($this->managed($blocker), 'Waiting again');
        $em->flush();
        $em->clear();
    }

    private function close(Team $team, Task $task, Developer $author): void
    {
        $em = $this->entityManager();
        $em->clear();
        /** @var SprintClosing $closing */
        $closing = static::getContainer()->get('test.'.SprintClosing::class);
        $closing->close((int) $team->getId(), [(int) $task->getId() => ['done' => 2.0, 'remaining' => 4.0, 'comment' => 'Harder than expected']], $this->managed($author));
        $em->clear();
    }

    /**
     * @return list<int>
     */
    private function storedAssigneeIds(Task $task): array
    {
        return array_map('intval', $this->connection()->fetchFirstColumn(
            'SELECT developer_id FROM task_assignment WHERE task_id = ? ORDER BY assigned_at, id',
            [$task->getId()],
        ));
    }

    private function register(string $name, string $displayName): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($this->email($name), $displayName, self::PASSWORD);
    }

    private function email(string $name): string
    {
        return $name.'-'.$this->suffix.'@example.com';
    }

    private function loginAs(string $name): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->jsonRequest('POST', '/api/login', ['email' => $this->email($name), 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
    }

    private function managed(Developer $developer): Developer
    {
        if ($this->entityManager()->contains($developer)) {
            return $developer;
        }
        $managed = $this->entityManager()->find(Developer::class, $developer->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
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
