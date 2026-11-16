<?php

namespace App\Tests\Functional\TaskFilters;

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
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 057: the combinable filters of the backlog (GET /api/teams/{id}/backlog) and of the closed
 * sprints (GET /api/sprints/{id}, the items of the sprint).
 *
 * Contract (same filters as the Kanban, TASK 039; repeated query parameters, all optional):
 * - project, type, team: integer ids (task.project, task.type, task.team). On a closed sprint too,
 *   team is the current team of the task, not the team of the sprint (TASK 157, replaces TASK 124).
 * - assignee: integer developer id, matched when the developer is assigned to the task.
 * - status: todo | in_progress | done. On the backlog, the current task status. On a closed sprint,
 *   the status recorded at the end of the sprint (occurrence.statusAtEnd).
 * - Values of one parameter are ORed, the parameters are ANDed; an absent filter adds nothing.
 * - Filters only restrict what is listed: the order (backlogPosition ASC, id ASC on the backlog;
 *   order of entry on a closed sprint) is never changed, and no data is modified. The flags of the
 *   backlog (includeDone, includeInActiveSprint) keep their meaning and still apply.
 * - Invalid value (non-integer id, unknown status, empty value): 422 {"error"}. A valid value that
 *   matches nothing: 200 with no items.
 * - Unknown team (backlog) or unknown sprint (closed sprint): 404 unchanged.
 */
final class TaskFiltersApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;
    private int $sprintCount = 0;
    private Developer $alice;
    private Developer $bob;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->register('alice@example.com', 'Alice');
        $this->bob = $this->register('bob@example.com', 'Bob');
        $this->loginAs('alice@example.com');
    }

    // ---------------------------------------------------------------- backlog: each filter

    public function testBacklogFiltersByProject(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $projectA = $this->newProject();
        $projectB = $this->newProject();
        $inA = $this->persistTask($team, $type, 0, $projectA);
        $inB = $this->persistTask($team, $type, 1, $projectB);

        $body = $this->backlog($team, 'project='.$projectA->getId());

        self::assertSame([$inA->getId()], $this->ids($body));
        self::assertNotContains($inB->getId(), $this->ids($body));
    }

    public function testBacklogFiltersByType(): void
    {
        [$team, $typeA] = $this->newTeamWithType();
        $typeB = $this->newAssociatedType($team, 0);
        $withA = $this->persistTask($team, $typeA, 0);
        $withB = $this->persistTask($team, $typeB, 1);

        $body = $this->backlog($team, 'type='.$typeB->getId());

        self::assertSame([$withB->getId()], $this->ids($body));
        self::assertNotContains($withA->getId(), $this->ids($body));
    }

    public function testBacklogFiltersByAssignee(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $assignedToBob = $this->persistTask($team, $type, 0);
        $unassigned = $this->persistTask($team, $type, 1);
        $this->assign($assignedToBob, $this->bob);

        $body = $this->backlog($team, 'assignee='.$this->bob->getId());

        self::assertSame([$assignedToBob->getId()], $this->ids($body));
        self::assertNotContains($unassigned->getId(), $this->ids($body));
    }

    public function testBacklogFiltersByTeam(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $task = $this->persistTask($team, $type, 0);
        [$otherTeam] = $this->newTeamWithType();

        self::assertSame([$task->getId()], $this->ids($this->backlog($team, 'team='.$team->getId())));
        self::assertSame([], $this->ids($this->backlog($team, 'team='.$otherTeam->getId())));
    }

    public function testBacklogFiltersByStatus(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $todo = $this->persistTask($team, $type, 0);
        $inProgress = $this->persistTask($team, $type, 1);
        $this->setTaskStatus($inProgress, TaskStatus::InProgress);

        $body = $this->backlog($team, 'status=in_progress');

        self::assertSame([$inProgress->getId()], $this->ids($body));
        self::assertNotContains($todo->getId(), $this->ids($body));
    }

    // ---------------------------------------------------------------- backlog: combination

    public function testValuesOfOneFilterAreOred(): void
    {
        [$team, $typeA] = $this->newTeamWithType();
        $typeB = $this->newAssociatedType($team, 0);
        $typeC = $this->newAssociatedType($team, 0);
        $withA = $this->persistTask($team, $typeA, 0);
        $withB = $this->persistTask($team, $typeB, 1);
        $withC = $this->persistTask($team, $typeC, 2);

        $body = $this->backlog($team, 'type='.$typeA->getId().'&type='.$typeB->getId());

        self::assertSame([$withA->getId(), $withB->getId()], $this->ids($body));
        self::assertNotContains($withC->getId(), $this->ids($body));
    }

    public function testDifferentFiltersAreAnded(): void
    {
        [$team, $typeA] = $this->newTeamWithType();
        $typeB = $this->newAssociatedType($team, 0);
        $project = $this->newProject();
        $matching = $this->persistTask($team, $typeA, 0, $project);
        $otherType = $this->persistTask($team, $typeB, 1, $project);
        $otherProject = $this->persistTask($team, $typeA, 2);

        $body = $this->backlog($team, 'project='.$project->getId().'&type='.$typeA->getId());

        self::assertSame([$matching->getId()], $this->ids($body));
        self::assertNotContains($otherType->getId(), $this->ids($body));
        self::assertNotContains($otherProject->getId(), $this->ids($body));
    }

    public function testFiltersNeverChangeTheOrderOrTheData(): void
    {
        [$team, $typeA] = $this->newTeamWithType();
        $typeB = $this->newAssociatedType($team, 0);
        $first = $this->persistTask($team, $typeA, 0);
        $second = $this->persistTask($team, $typeB, 1);
        $third = $this->persistTask($team, $typeA, 2);

        $unfiltered = $this->backlog($team);
        $filtered = $this->backlog($team, 'type='.$typeA->getId());

        self::assertSame([$first->getId(), $third->getId()], $this->ids($filtered));
        self::assertSame(
            [$first->getId(), $second->getId(), $third->getId()],
            $this->ids($unfiltered),
        );
        self::assertSame(
            array_column($this->itemsById($unfiltered, [$first->getId(), $third->getId()]), 'backlogPosition'),
            array_column($filtered['items'], 'backlogPosition'),
        );
    }

    public function testBacklogFiltersKeepTheFlags(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $done = $this->persistTask($team, $type, 0);
        $this->setTaskStatus($done, TaskStatus::Done);

        self::assertSame([], $this->ids($this->backlog($team, 'status=done')));
        self::assertSame([$done->getId()], $this->ids($this->backlog($team, 'status=done&includeDone=1')));
    }

    public function testAMatchingNothingGivesAnEmptyBacklog(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $this->persistTask($team, $type, 0);

        $body = $this->backlog($team, 'project=999999999');

        self::assertSame([], $body['items']);
        self::assertArrayHasKey('team', $body);
    }

    // ---------------------------------------------------------------- backlog: errors

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidBacklogFilters(): iterable
    {
        yield 'non integer id' => ['project=abc'];
        yield 'empty id' => ['type='];
        yield 'negative id' => ['assignee=-1'];
        yield 'unknown status' => ['status=blocked'];
        yield 'empty status' => ['status='];
    }

    #[DataProvider('invalidBacklogFilters')]
    public function testAnInvalidBacklogFilterIsRejectedWith422(string $query): void
    {
        [$team, $type] = $this->newTeamWithType();
        $this->persistTask($team, $type, 0);

        $this->client->request('GET', '/api/teams/'.$team->getId().'/backlog?'.$query);

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
    }

    public function testTheBacklogOfAnUnknownTeamStillReturns404WithFilters(): void
    {
        $this->client->request('GET', '/api/teams/999999999/backlog?project=1');

        self::assertResponseStatusCodeSame(404);
        self::assertSame(['error' => 'Team not found.'], $this->responseJson());
    }

    // ---------------------------------------------------------------- closed sprint: each filter

    public function testClosedSprintItemsFilterByProject(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $projectA = $this->newProject();
        $inA = $this->persistTask($team, $type, 0, $projectA);
        $inB = $this->persistTask($team, $type, 1);
        $sprint = $this->closedSprintWith([$inA, $inB]);

        $body = $this->closedSprint($sprint, 'project='.$projectA->getId());

        self::assertSame([$inA->getId()], $this->itemIds($body));
    }

    public function testClosedSprintItemsFilterByType(): void
    {
        [$team, $typeA] = $this->newTeamWithType();
        $typeB = $this->newAssociatedType($team, 0);
        $withA = $this->persistTask($team, $typeA, 0);
        $withB = $this->persistTask($team, $typeB, 1);
        $sprint = $this->closedSprintWith([$withA, $withB]);

        $body = $this->closedSprint($sprint, 'type='.$typeB->getId());

        self::assertSame([$withB->getId()], $this->itemIds($body));
    }

    public function testClosedSprintItemsFilterByAssignee(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $assigned = $this->persistTask($team, $type, 0);
        $this->assign($assigned, $this->bob);
        $unassigned = $this->persistTask($team, $type, 1);
        $sprint = $this->closedSprintWith([$assigned, $unassigned]);

        $body = $this->closedSprint($sprint, 'assignee='.$this->bob->getId());

        self::assertSame([$assigned->getId()], $this->itemIds($body));
    }

    public function testClosedSprintItemsFilterByTeam(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $task = $this->persistTask($team, $type, 0);
        $sprint = $this->closedSprintWith([$task]);
        [$otherTeam] = $this->newTeamWithType();

        self::assertSame([$task->getId()], $this->itemIds($this->closedSprint($sprint, 'team='.$team->getId())));
        self::assertSame([], $this->itemIds($this->closedSprint($sprint, 'team='.$otherTeam->getId())));
    }

    public function testClosedSprintItemsFilterByTheStatusRecordedAtTheEnd(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $done = $this->persistTask($team, $type, 0);
        $this->setTaskStatus($done, TaskStatus::Done);
        $todo = $this->persistTask($team, $type, 1);
        $sprint = $this->closedSprintWith([$done, $todo]);

        $body = $this->closedSprint($sprint, 'status=done');

        self::assertSame([$done->getId()], $this->itemIds($body));
    }

    // ---------------------------------------------------------------- closed sprint: combination, order, errors

    public function testClosedSprintFiltersAreCombinedAndKeepTheOrderOfEntry(): void
    {
        [$team, $typeA] = $this->newTeamWithType();
        $typeB = $this->newAssociatedType($team, 0);
        $project = $this->newProject();
        $first = $this->persistTask($team, $typeA, 0, $project);
        $skipped = $this->persistTask($team, $typeB, 1, $project);
        $third = $this->persistTask($team, $typeA, 2, $project);
        $sprint = $this->closedSprintWith([$third, $skipped, $first]);

        $body = $this->closedSprint($sprint, 'type='.$typeA->getId().'&project='.$project->getId());

        self::assertSame([$third->getId(), $first->getId()], $this->itemIds($body));
    }

    public function testClosedSprintWithoutFilterListsEveryItem(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $a = $this->persistTask($team, $type, 0);
        $b = $this->persistTask($team, $type, 1);
        $sprint = $this->closedSprintWith([$a, $b]);

        self::assertSame([$a->getId(), $b->getId()], $this->itemIds($this->closedSprint($sprint, '')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidClosedSprintFilters(): iterable
    {
        yield 'non integer id' => ['team=abc'];
        yield 'unknown status' => ['status=archived'];
        yield 'empty value' => ['assignee='];
    }

    #[DataProvider('invalidClosedSprintFilters')]
    public function testAnInvalidClosedSprintFilterIsRejectedWith422(string $query): void
    {
        [$team, $type] = $this->newTeamWithType();
        $sprint = $this->closedSprintWith([$this->persistTask($team, $type, 0)]);

        $this->client->request('GET', '/api/sprints/'.$sprint->getId().'?'.$query);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $this->responseJson());
    }

    public function testAnUnknownSprintStillReturns404WithFilters(): void
    {
        $this->client->request('GET', '/api/sprints/999999999?project=1');

        self::assertResponseStatusCodeSame(404);
    }

    // ---------------------------------------------------------------- TASK 168: type at entry

    /**
     * TASK 168: on a closed sprint, the type filter applies to the type the task had when it
     * entered the sprint (occurrence.typeAtEntry, the one shown on the row), not to its current type.
     */
    public function testClosedSprintTypeFilterAppliesToTheTypeAtEntry(): void
    {
        [$team, $oldType] = $this->newTeamWithType();
        $newType = $this->newAssociatedType($team, 0);
        $task = $this->persistTask($team, $oldType, 0);
        $sprint = $this->closedSprintWith([$task]);
        $this->reassignType($task, $newType);

        self::assertSame([$task->getId()], $this->itemIds($this->closedSprint($sprint, 'type='.$oldType->getId())));
        self::assertSame([], $this->itemIds($this->closedSprint($sprint, 'type='.$newType->getId())));
    }

    /**
     * TASK 168: same rule on the meeting report of a closed sprint.
     */
    public function testMeetingReportTypeFilterAppliesToTheTypeAtEntry(): void
    {
        [$team, $oldType] = $this->newTeamWithType();
        $newType = $this->newAssociatedType($team, 0);
        $task = $this->persistTask($team, $oldType, 0);
        $sprint = $this->closedSprintWith([$task]);
        $this->reassignType($task, $newType);

        self::assertSame([$task->getId()], $this->meetingReportTaskIds($sprint, 'type='.$oldType->getId()));
        self::assertSame([], $this->meetingReportTaskIds($sprint, 'type='.$newType->getId()));
    }

    /**
     * TASK 168: a type deleted after the closing still filters the sprint.
     */
    public function testClosedSprintFiltersOnADeletedTypeAtEntry(): void
    {
        [$team, $deletedType] = $this->newTeamWithType();
        $otherType = $this->newAssociatedType($team, 0);
        $task = $this->persistTask($team, $deletedType, 0);
        $other = $this->persistTask($team, $otherType, 1);
        $sprint = $this->closedSprintWith([$task, $other]);
        $this->reassignType($task, $otherType);
        $this->deleteType($deletedType);

        self::assertSame([$task->getId()], $this->itemIds($this->closedSprint($sprint, 'type='.$deletedType->getId())));
    }

    /**
     * TASK 168: GET /api/sprints/{id} lists in "types" the types at entry of every participation of
     * the sprint ({id, name}, each once, in the order of entry), deleted types included, whatever
     * the filters: they are the choices of the type filter of the view.
     */
    public function testClosedSprintListsTheTypesAtEntryOfItsParticipations(): void
    {
        [$team, $deletedType] = $this->newTeamWithType();
        $otherType = $this->newAssociatedType($team, 0);
        $first = $this->persistTask($team, $deletedType, 0);
        $second = $this->persistTask($team, $otherType, 1);
        $third = $this->persistTask($team, $deletedType, 2);
        $sprint = $this->closedSprintWith([$first, $second, $third]);
        $this->reassignType($first, $otherType);
        $this->reassignType($third, $otherType);
        $this->deleteType($deletedType);

        $expected = [
            ['id' => $deletedType->getId(), 'name' => $deletedType->getName()],
            ['id' => $otherType->getId(), 'name' => $otherType->getName()],
        ];
        self::assertSame($expected, $this->closedSprint($sprint, '')['types']);
        self::assertSame($expected, $this->closedSprint($sprint, 'type='.$otherType->getId())['types']);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Task ids of the rows of the meeting report (each row is an occurrence).
     *
     * @return list<int>
     */
    private function meetingReportTaskIds(Sprint $sprint, string $query): array
    {
        $this->client->request('GET', '/api/sprints/'.$sprint->getId().'/meeting-report'.('' === $query ? '' : '?'.$query));
        self::assertResponseStatusCodeSame(200);
        $occurrenceIds = array_map(static fn (array $row): int => $row['id'], $this->responseJson()['rows']);

        return array_map(function (int $occurrenceId): int {
            $occurrence = $this->entityManager()->find(SprintOccurrence::class, $occurrenceId);
            self::assertNotNull($occurrence);

            return (int) $occurrence->getTask()->getId();
        }, $occurrenceIds);
    }

    private function reassignType(Task $task, TaskType $type): void
    {
        $this->managed($task)->reassignType($this->managed($type));
        $this->entityManager()->flush();
    }

    private function deleteType(TaskType $type): void
    {
        $this->managed($type)->markAsDeleted();
        $this->entityManager()->flush();
    }

    /**
     * @return array<mixed>
     */
    private function backlog(Team $team, string $query = ''): array
    {
        $this->client->request('GET', '/api/teams/'.$team->getId().'/backlog'.('' === $query ? '' : '?'.$query));
        self::assertResponseStatusCodeSame(200);

        return $this->responseJson();
    }

    /**
     * @return array<mixed>
     */
    private function closedSprint(Sprint $sprint, string $query): array
    {
        $this->client->request('GET', '/api/sprints/'.$sprint->getId().('' === $query ? '' : '?'.$query));
        self::assertResponseStatusCodeSame(200);

        return $this->responseJson();
    }

    /**
     * @param array<mixed> $body
     *
     * @return list<int>
     */
    private function ids(array $body): array
    {
        return array_map(static fn (array $item): int => $item['id'], $body['items']);
    }

    /**
     * @param array<mixed> $body
     *
     * @return list<int>
     */
    private function itemIds(array $body): array
    {
        return array_map(static fn (array $item): int => $item['task']['id'], $body['items']);
    }

    /**
     * @param array<mixed> $body
     * @param list<int>    $ids
     *
     * @return list<array<mixed>>
     */
    private function itemsById(array $body, array $ids): array
    {
        return array_values(array_filter($body['items'], static fn (array $item): bool => in_array($item['id'], $ids, true)));
    }

    /**
     * Closed sprint holding the given tasks, in the given order of entry (one sprint per call).
     *
     * @param list<Task> $tasks
     */
    private function closedSprintWith(array $tasks): Sprint
    {
        $team = $this->managed($tasks[0]->getTeam());
        $em = $this->entityManager();
        $sprint = new Sprint($team, ++$this->sprintCount, 'Sprint '.$this->sprintCount.' - '.$this->suffix, new \DateTimeImmutable('-2 weeks'));
        $em->persist($sprint);
        $em->flush();

        foreach ($tasks as $task) {
            $task = $this->managed($task);
            $occurrence = SprintOccurrence::planned($sprint, $task, null);
            $occurrence->recordClosing($task->getStatus(), 0.0, null);
            $em->persist($occurrence);
            $em->flush();
        }

        $sprint->close(new \DateTimeImmutable('-1 day'));
        $em->flush();

        return $sprint;
    }

    /**
     * @return array{Team, TaskType}
     */
    private function newTeamWithType(int $requiredApprovals = 0): array
    {
        $team = new Team('Filter team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $this->entityManager()->persist($team);
        $this->entityManager()->flush();

        return [$team, $this->newAssociatedType($team, $requiredApprovals)];
    }

    private function newAssociatedType(Team $team, int $requiredApprovals): TaskType
    {
        $em = $this->entityManager();
        $type = new TaskType('Filter type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($this->managed($team), $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

        return $type;
    }

    private function newProject(): Project
    {
        $em = $this->entityManager();
        $project = new Project('Filter project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $em->persist($project);
        $em->flush();

        return $project;
    }

    private function persistTask(Team $team, TaskType $type, int $position, ?Project $project = null): Task
    {
        $em = $this->entityManager();
        $project = null === $project ? $this->newProject() : $this->managed($project);
        $task = new Task('Filter task', $project, $this->managed($team), $this->managed($type), $this->managed($this->alice));
        $task->setBacklogPosition($position);
        $em->persist($task);
        $em->flush();

        return $task;
    }

    private function assign(Task $task, Developer $developer): void
    {
        $task = $this->managed($task);
        $task->assign($this->managed($developer));
        $this->entityManager()->flush();
    }

    /**
     * No transition API used here: the status is set in the database.
     */
    private function setTaskStatus(Task $task, TaskStatus $status): void
    {
        $this->connection()->executeStatement('UPDATE task SET status = ? WHERE id = ?', [$status->value, $task->getId()]);
        $this->entityManager()->refresh($task);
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
     * Entity of the current kernel's entity manager (the kernel is rebooted between requests).
     *
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function managed(object $entity): object
    {
        $em = $this->entityManager();
        if ($em->contains($entity)) {
            return $entity;
        }
        $managed = $em->find($entity::class, $entity->getId());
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
