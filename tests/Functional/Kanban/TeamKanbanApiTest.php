<?php

namespace App\Tests\Functional\Kanban;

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
use App\Tests\Functional\TaskViewComparisonTrait;

/**
 * TASK 039: GET /api/teams/{id}/kanban, any authenticated developer (the Kanban of the team's
 * active sprint, to be implemented next to App\Controller\Api\TeamBacklogController).
 *
 * Contract:
 * - 200 application/json {"team": {"id", "name", "archived"}, "sprint": Sprint | null,
 *   "columns": [Column, Column, Column]}.
 * - Sprint = {"id", "number", "name", "startedAt"} of the team's sprint not closed (endedAt null),
 *   null when the team has no active sprint (the columns are then all empty: still 200).
 * - Columns are fixed and always in this order: {"status": "todo", "title": "To do", "items"},
 *   {"status": "in_progress", "title": "In progress", "items"}, {"status": "done", "title": "Done",
 *   "items"}. Status values are those of App\Domain\Task\TaskStatus.
 * - Items = the task JSON of GET /api/tasks/{id} (App\Service\Task\TaskViewFactory), exactly its
 *   18 keys: no "inActiveSprint", no blockage comment. "blocked" tells whether the task is blocked.
 * - Items = the non-archived tasks that take part in the active sprint, Done included (no flag).
 *   Tasks of closed sprints, tasks in no sprint and tasks of other teams' sprints are not listed.
 * - A task sits in the column of its stored status. Blocking does not change the status nor the
 *   column (the blocked flag replaces it visually).
 * - Within a column: backlogPosition ASC, then id ASC (the backlog order).
 * - Filters (query string, repeated parameters, all optional): project, type, assignee, team,
 *   status. Values of one parameter are ORed, the parameters are ANDed. project/type/assignee/team
 *   take integer ids (assignee: a developer id, matched when assigned to the task); status takes
 *   todo | in_progress | done. Filters only restrict what is listed: the columns stay all three,
 *   the data and the backlog order are never modified.
 * - Invalid filter value (non-integer id, unknown status, empty value): 422 {"error"}. A valid id
 *   that matches nothing gives 200 with empty columns.
 * - Anonymous: 401 JSON of the firewall. Unknown team: 404 {"error": "Team not found."}.
 * - No 403: like the backlog, the Kanban is readable by any authenticated developer.
 */
final class TeamKanbanApiTest extends WebTestCase
{
    use TaskViewComparisonTrait;

    private const string PASSWORD = 'S3cret-password!';

    /** @var list<string> */
    private const array TASK_KEYS = [
        'id', 'title', 'description', 'dod', 'project', 'team', 'type', 'storyPoints', 'status',
        'backlogPosition', 'blocked', 'readyForWork', 'approvalCount', 'requiredApprovals',
        'creator', 'assignees', 'version', 'createdAt', 'updatedAt',
    ];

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
    }

    // ---------------------------------------------------------------- access

    public function testAnonymousKanbanIsRejected(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $this->addToSprint($this->persistTask($team, $type, 0), closed: false);
        $teamId = $team->getId();

        $this->client->request('GET', '/api/teams/'.$teamId.'/kanban');

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
    }

    public function testTheKanbanOfAnUnknownTeamReturns404(): void
    {
        $this->loginAs('bob@example.com');

        $this->client->request('GET', '/api/teams/999999999/kanban');

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['error' => 'Team not found.'], $this->responseJson());
    }

    public function testAnyAuthenticatedDeveloperCanReadTheKanbanOfATeamTheyDoNotBelongTo(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $this->addToSprint($this->persistTask($team, $type, 0), closed: false);
        $this->loginAs('bob@example.com');

        $board = $this->kanban($team);

        self::assertSame(['id' => $team->getId(), 'name' => $team->getName(), 'archived' => false], $board['team']);
    }

    // ---------------------------------------------------------------- shape

    public function testTheBoardHasTeamSprintAndTheThreeFixedColumnsInOrder(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $sprint = $this->addToSprint($this->persistTask($team, $type, 0), closed: false);
        $this->loginAs('bob@example.com');

        $board = $this->kanban($team);

        $keys = array_keys($board);
        sort($keys);
        self::assertSame(['columns', 'sprint', 'team'], $keys);

        self::assertSame(['id', 'name', 'archived'], array_keys($board['team']));
        self::assertSame(['id', 'number', 'name', 'startedAt'], array_keys($board['sprint']));
        self::assertSame($sprint->getId(), $board['sprint']['id']);
        self::assertSame($sprint->getNumber(), $board['sprint']['number']);
        self::assertSame($sprint->getName(), $board['sprint']['name']);
        self::assertIsString($board['sprint']['startedAt']);

        self::assertCount(3, $board['columns']);
        self::assertSame(['todo', 'in_progress', 'done'], array_column($board['columns'], 'status'));
        self::assertSame(['To do', 'In progress', 'Done'], array_column($board['columns'], 'title'));
        foreach ($board['columns'] as $column) {
            self::assertSame(['status', 'title', 'items'], array_keys($column));
        }
    }

    public function testAnItemIsExactlyTheTaskJsonOfTheTaskDetail(): void
    {
        [$team, $type] = $this->newTeamWithType(1);
        $task = $this->persistTask($team, $type, 0);
        $this->addToSprint($task, closed: false);
        $this->loginAs('bob@example.com');

        $item = $this->kanban($team)['columns'][0]['items'][0];

        $keys = array_keys($item);
        sort($keys);
        $expectedKeys = self::TASK_KEYS;
        sort($expectedKeys);
        self::assertSame($expectedKeys, $keys);

        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);
        self::assertTaskViewSameAsDetail($item, $this->responseJson());
    }

    // ---------------------------------------------------------------- active sprint selection

    public function testOnlyTheTasksOfTheActiveSprintAreShown(): void
    {
        [$team, $type] = $this->newTeamWithType();
        [$otherTeam, $otherType] = $this->newTeamWithType();
        $inClosed = $this->persistTask($team, $type, 0);
        $inActive = $this->persistTask($team, $type, 1);
        $inNoSprint = $this->persistTask($team, $type, 2);
        $inOtherTeamSprint = $this->persistTask($otherTeam, $otherType, 0);
        $this->addToSprint($inClosed, closed: true);
        $activeSprint = $this->addToSprint($inActive, closed: false);
        $this->addToSprint($inOtherTeamSprint, closed: false);
        $this->loginAs('bob@example.com');

        $board = $this->kanban($team);

        self::assertSame($activeSprint->getId(), $board['sprint']['id']);
        self::assertSame([$inActive->getId()], $this->allIds($board));
        self::assertNotContains($inNoSprint->getId(), $this->allIds($board));
    }

    public function testTheSprintIsNullAndTheColumnsEmptyWhenTheTeamHasNoActiveSprint(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $this->addToSprint($this->persistTask($team, $type, 0), closed: true);
        $this->loginAs('bob@example.com');

        $board = $this->kanban($team);

        self::assertNull($board['sprint']);
        self::assertSame(['todo', 'in_progress', 'done'], array_column($board['columns'], 'status'));
        self::assertSame([], $this->allIds($board));
    }

    public function testTheSprintIsNullWhenTheTeamHasNoSprintAtAll(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $this->persistTask($team, $type, 0);
        $this->loginAs('bob@example.com');

        $board = $this->kanban($team);

        self::assertNull($board['sprint']);
        self::assertCount(3, $board['columns']);
        self::assertSame([], $this->allIds($board));
    }

    public function testArchivedTasksAreNotShown(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $kept = $this->persistTask($team, $type, 1);
        $archived = $this->persistTask($team, $type, 0);
        $this->addToSprint($kept, closed: false);
        $this->addToSprint($archived, closed: false);
        $archived = $this->managed($archived);
        $archived->archive($this->managed($this->bob), 'Abandoned');
        $this->entityManager()->flush();
        $this->loginAs('bob@example.com');

        self::assertSame([$kept->getId()], $this->allIds($this->kanban($team)));
    }

    // ---------------------------------------------------------------- columns and ordering

    public function testDoneTasksAreIncludedWithoutAnyFlag(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $done = $this->persistTask($team, $type, 0);
        $this->setTaskStatus($done, TaskStatus::Done);
        $this->addToSprint($done, closed: false);
        $this->loginAs('bob@example.com');

        $board = $this->kanban($team);

        self::assertSame([$done->getId()], $this->idsOfColumn($board, 'done'));
        self::assertSame([], $this->idsOfColumn($board, 'todo'));
        self::assertSame([], $this->idsOfColumn($board, 'in_progress'));
    }

    public function testEachTaskSitsInTheColumnOfItsStatus(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $todo = $this->persistTask($team, $type, 0);
        $inProgress = $this->persistTask($team, $type, 1);
        $done = $this->persistTask($team, $type, 2);
        $this->setTaskStatus($inProgress, TaskStatus::InProgress);
        $this->setTaskStatus($done, TaskStatus::Done);
        $this->addToSprint($todo, closed: false);
        $this->addToSprint($inProgress, closed: false);
        $this->addToSprint($done, closed: false);
        $this->loginAs('bob@example.com');

        $board = $this->kanban($team);

        self::assertSame([$todo->getId()], $this->idsOfColumn($board, 'todo'));
        self::assertSame([$inProgress->getId()], $this->idsOfColumn($board, 'in_progress'));
        self::assertSame([$done->getId()], $this->idsOfColumn($board, 'done'));
        foreach ($board['columns'] as $column) {
            foreach ($column['items'] as $item) {
                self::assertSame($column['status'], $item['status']);
            }
        }
    }

    public function testTasksOfAColumnFollowTheBacklogOrder(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $bottom = $this->persistTask($team, $type, 5);
        $top = $this->persistTask($team, $type, -3);
        $middleFirst = $this->persistTask($team, $type, 0);
        $middleSecond = $this->persistTask($team, $type, 0);
        $doneEarly = $this->persistTask($team, $type, -10);
        $this->setTaskStatus($doneEarly, TaskStatus::Done);
        foreach ([$bottom, $top, $middleFirst, $middleSecond, $doneEarly] as $task) {
            $this->addToSprint($task, closed: false);
        }
        $this->loginAs('bob@example.com');

        $board = $this->kanban($team);

        // Equal positions are ordered by id ASC; the order is per column.
        self::assertSame(
            [$top->getId(), $middleFirst->getId(), $middleSecond->getId(), $bottom->getId()],
            $this->idsOfColumn($board, 'todo'),
        );
        self::assertSame([$doneEarly->getId()], $this->idsOfColumn($board, 'done'));
    }

    public function testABlockedTaskStaysInItsColumnWithItsStatusAndTheBlockedFlag(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $blockedInProgress = $this->persistTask($team, $type, 0);
        $blockedTodo = $this->persistTask($team, $type, 1);
        $this->setTaskStatus($blockedInProgress, TaskStatus::InProgress);
        $this->addToSprint($blockedInProgress, closed: false);
        $this->addToSprint($blockedTodo, closed: false);
        $blockedInProgress = $this->managed($blockedInProgress);
        $blockedInProgress->block($this->managed($this->bob), 'Waiting for the API');
        $blockedTodo = $this->managed($blockedTodo);
        $blockedTodo->block($this->managed($this->bob), 'Waiting for design');
        $this->entityManager()->flush();
        $this->loginAs('bob@example.com');

        $board = $this->kanban($team);

        self::assertSame([$blockedInProgress->getId()], $this->idsOfColumn($board, 'in_progress'));
        self::assertSame([$blockedTodo->getId()], $this->idsOfColumn($board, 'todo'));
        self::assertSame([], $this->idsOfColumn($board, 'done'));

        $inProgressItem = $board['columns'][1]['items'][0];
        self::assertSame('in_progress', $inProgressItem['status']);
        self::assertTrue($inProgressItem['blocked']);
        self::assertFalse($inProgressItem['readyForWork']);
        self::assertArrayNotHasKey('blockages', $inProgressItem);
        self::assertArrayNotHasKey('comment', $inProgressItem);
    }

    // ---------------------------------------------------------------- filters

    public function testFilterByProjectListsTheTasksOfTheGivenProjects(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $projectA = $this->newProject();
        $projectB = $this->newProject();
        $projectC = $this->newProject();
        $inA = $this->persistTask($team, $type, 0, $projectA);
        $inB = $this->persistTask($team, $type, 1, $projectB);
        $inC = $this->persistTask($team, $type, 2, $projectC);
        foreach ([$inA, $inB, $inC] as $task) {
            $this->addToSprint($task, closed: false);
        }
        $this->loginAs('bob@example.com');

        self::assertSame([$inA->getId()], $this->allIds($this->kanban($team, '?project='.$projectA->getId())));
        self::assertSame(
            [$inA->getId(), $inB->getId()],
            $this->allIds($this->kanban($team, '?project='.$projectA->getId().'&project='.$projectB->getId())),
        );
    }

    public function testFilterByTypeListsTheTasksOfTheGivenTypes(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $otherType = $this->newAssociatedType($team, 0);
        $ofType = $this->persistTask($team, $type, 0);
        $ofOtherType = $this->persistTask($team, $otherType, 1);
        $this->addToSprint($ofType, closed: false);
        $this->addToSprint($ofOtherType, closed: false);
        $this->loginAs('bob@example.com');

        self::assertSame([$ofType->getId()], $this->allIds($this->kanban($team, '?type='.$type->getId())));
        self::assertSame(
            [$ofType->getId(), $ofOtherType->getId()],
            $this->allIds($this->kanban($team, '?type='.$type->getId().'&type='.$otherType->getId())),
        );
    }

    public function testFilterByAssigneeListsTheTasksAssignedToAnyOfTheGivenDevelopers(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $aliceOnly = $this->persistTask($team, $type, 0);
        $bobOnly = $this->persistTask($team, $type, 1);
        $both = $this->persistTask($team, $type, 2);
        $unassigned = $this->persistTask($team, $type, 3);
        $aliceOnly = $this->managed($aliceOnly);
        $aliceOnly->assign($this->managed($this->alice));
        $bobOnly = $this->managed($bobOnly);
        $bobOnly->assign($this->managed($this->bob));
        $both = $this->managed($both);
        $both->assign($this->managed($this->alice));
        $both->assign($this->managed($this->bob));
        $this->entityManager()->flush();
        foreach ([$aliceOnly, $bobOnly, $both, $unassigned] as $task) {
            $this->addToSprint($task, closed: false);
        }
        $this->loginAs('bob@example.com');
        $aliceId = $this->alice->getId();
        $bobId = $this->bob->getId();

        self::assertSame(
            [$aliceOnly->getId(), $both->getId()],
            $this->allIds($this->kanban($team, '?assignee='.$aliceId)),
        );
        self::assertSame(
            [$bobOnly->getId(), $both->getId()],
            $this->allIds($this->kanban($team, '?assignee='.$bobId)),
        );
        self::assertSame(
            [$aliceOnly->getId(), $bobOnly->getId(), $both->getId()],
            $this->allIds($this->kanban($team, '?assignee='.$aliceId.'&assignee='.$bobId)),
        );
    }

    public function testFilterByTeamKeepsTheTeamTasksAndAnotherTeamMatchesNothing(): void
    {
        [$team, $type] = $this->newTeamWithType();
        [$otherTeam] = $this->newTeamWithType();
        $task = $this->persistTask($team, $type, 0);
        $this->addToSprint($task, closed: false);
        $this->loginAs('bob@example.com');

        self::assertSame([$task->getId()], $this->allIds($this->kanban($team, '?team='.$team->getId())));
        self::assertSame([], $this->allIds($this->kanban($team, '?team='.$otherTeam->getId())));
    }

    public function testFilterByStatusKeepsAllColumnsAndListsOnlyTheGivenStatuses(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $todo = $this->persistTask($team, $type, 0);
        $inProgress = $this->persistTask($team, $type, 1);
        $done = $this->persistTask($team, $type, 2);
        $this->setTaskStatus($inProgress, TaskStatus::InProgress);
        $this->setTaskStatus($done, TaskStatus::Done);
        foreach ([$todo, $inProgress, $done] as $task) {
            $this->addToSprint($task, closed: false);
        }
        $this->loginAs('bob@example.com');

        $onlyDone = $this->kanban($team, '?status=done');
        self::assertSame(['todo', 'in_progress', 'done'], array_column($onlyDone['columns'], 'status'));
        self::assertSame([], $this->idsOfColumn($onlyDone, 'todo'));
        self::assertSame([], $this->idsOfColumn($onlyDone, 'in_progress'));
        self::assertSame([$done->getId()], $this->idsOfColumn($onlyDone, 'done'));

        $todoAndInProgress = $this->kanban($team, '?status=todo&status=in_progress');
        self::assertSame([$todo->getId()], $this->idsOfColumn($todoAndInProgress, 'todo'));
        self::assertSame([$inProgress->getId()], $this->idsOfColumn($todoAndInProgress, 'in_progress'));
        self::assertSame([], $this->idsOfColumn($todoAndInProgress, 'done'));
    }

    public function testDifferentFiltersAreCombinedWithAnd(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $project = $this->newProject();
        $otherProject = $this->newProject();
        $todoInProject = $this->persistTask($team, $type, 0, $project);
        $doneInProject = $this->persistTask($team, $type, 1, $project);
        $todoElsewhere = $this->persistTask($team, $type, 2, $otherProject);
        $this->setTaskStatus($doneInProject, TaskStatus::Done);
        foreach ([$todoInProject, $doneInProject, $todoElsewhere] as $task) {
            $this->addToSprint($task, closed: false);
        }
        $this->loginAs('bob@example.com');

        $board = $this->kanban($team, '?project='.$project->getId().'&status=todo');

        self::assertSame([$todoInProject->getId()], $this->allIds($board));
    }

    public function testFiltersDoNotChangeTheDataNorTheBacklogOrder(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $project = $this->newProject();
        $first = $this->persistTask($team, $type, -2, $project);
        $hidden = $this->persistTask($team, $type, -1);
        $last = $this->persistTask($team, $type, 3, $project);
        $this->setTaskStatus($hidden, TaskStatus::Done);
        $this->addToSprint($first, closed: false);
        $this->addToSprint($hidden, closed: false);
        $this->addToSprint($last, closed: false);
        $this->loginAs('bob@example.com');
        $before = $this->positionsAndStatuses([$first, $hidden, $last]);

        $filtered = $this->kanban($team, '?project='.$project->getId().'&status=todo');
        self::assertSame([$first->getId(), $last->getId()], $this->allIds($filtered));

        self::assertSame([$first->getId(), $last->getId()], $this->allIds($this->kanban($team, '?project='.$project->getId())));
        self::assertSame($before, $this->positionsAndStatuses([$first, $hidden, $last]));
        self::assertSame(
            [$first->getId(), $last->getId(), $hidden->getId()],
            $this->allIds($this->kanban($team)),
            'the unfiltered board keeps the backlog order',
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideInvalidFilters(): iterable
    {
        yield 'non-integer project' => ['?project=abc'];
        yield 'empty type' => ['?type='];
        yield 'non-integer assignee' => ['?assignee=1.5'];
        yield 'non-integer team' => ['?team=x'];
        yield 'unknown status' => ['?status=archived'];
        yield 'status with the blocked flag as a column' => ['?status=blocked'];
    }

    #[DataProvider('provideInvalidFilters')]
    public function testAnInvalidFilterValueIsRejectedWith422(string $query): void
    {
        [$team, $type] = $this->newTeamWithType();
        $this->addToSprint($this->persistTask($team, $type, 0), closed: false);
        $this->loginAs('bob@example.com');

        $this->client->request('GET', '/api/teams/'.$team->getId().'/kanban'.$query);

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
    }

    public function testAValidIdMatchingNothingGivesAnEmptyBoardWithTheSprint(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $sprint = $this->addToSprint($this->persistTask($team, $type, 0), closed: false);
        $this->loginAs('bob@example.com');

        $board = $this->kanban($team, '?project=999999999');

        self::assertSame($sprint->getId(), $board['sprint']['id']);
        self::assertSame([], $this->allIds($board));
        self::assertCount(3, $board['columns']);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array<string, mixed>
     */
    private function kanban(Team $team, string $query = ''): array
    {
        $this->client->request('GET', '/api/teams/'.$team->getId().'/kanban'.$query);
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        return $this->responseJson();
    }

    /**
     * @param array<string, mixed> $board
     *
     * @return list<int>
     */
    private function allIds(array $board): array
    {
        $ids = [];
        foreach ($board['columns'] as $column) {
            foreach ($column['items'] as $item) {
                $ids[] = $item['id'];
            }
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $board
     *
     * @return list<int>
     */
    private function idsOfColumn(array $board, string $status): array
    {
        foreach ($board['columns'] as $column) {
            if ($column['status'] === $status) {
                return array_map(static fn (array $item): int => $item['id'], $column['items']);
            }
        }

        self::fail('No column "'.$status.'".');
    }

    /**
     * @param list<Task> $tasks
     *
     * @return list<array{id: int, backlogPosition: int, status: string}>
     */
    private function positionsAndStatuses(array $tasks): array
    {
        $rows = [];
        foreach ($tasks as $task) {
            $this->client->request('GET', '/api/tasks/'.$task->getId());
            self::assertResponseStatusCodeSame(200);
            $body = $this->responseJson();
            $rows[] = ['id' => $body['id'], 'backlogPosition' => $body['backlogPosition'], 'status' => $body['status']];
        }

        return $rows;
    }

    /**
     * @return array{Team, TaskType}
     */
    private function newTeamWithType(int $requiredApprovals = 0): array
    {
        $team = new Team('Kanban team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $this->entityManager()->persist($team);
        $this->entityManager()->flush();

        return [$team, $this->newAssociatedType($team, $requiredApprovals)];
    }

    private function newAssociatedType(Team $team, int $requiredApprovals): TaskType
    {
        $em = $this->entityManager();
        $type = new TaskType('Kanban type '.$this->suffix.' '.bin2hex(random_bytes(3)));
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
        $project = new Project('Kanban project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $em->persist($project);
        $em->flush();

        return $project;
    }

    private function persistTask(Team $team, TaskType $type, int $position, ?Project $project = null): Task
    {
        $em = $this->entityManager();
        $project = null === $project ? $this->newProject() : $this->managed($project);
        $task = new Task('Kanban task', $project, $this->managed($team), $this->managed($type), $this->managed($this->alice));
        $task->setBacklogPosition($position);
        $em->persist($task);
        $em->flush();

        return $task;
    }

    /**
     * Puts the task in the team's active sprint (created on first use: one active sprint per team),
     * or in a new closed sprint when $closed. Returns the sprint the task was added to.
     */
    private function addToSprint(Task $task, bool $closed): Sprint
    {
        $em = $this->entityManager();
        $task = $this->managed($task);
        $team = $task->getTeam();

        if ($closed) {
            $sprint = new Sprint($team, ++$this->sprintCount, 'Sprint '.$this->sprintCount.' - '.$this->suffix, new \DateTimeImmutable('-2 weeks'));
            $em->persist($sprint);
            $occurrence = SprintOccurrence::planned($sprint, $task, null);
            $occurrence->recordClosing($task->getStatus(), 0.0, null);
            $sprint->close(new \DateTimeImmutable('-1 day'));
            $em->persist($occurrence);
            $em->flush();

            return $sprint;
        }

        $sprint = $em->getRepository(Sprint::class)->findOneBy(['team' => $team, 'endedAt' => null]);
        if (null === $sprint) {
            $sprint = new Sprint($team, ++$this->sprintCount, 'Sprint '.$this->sprintCount.' - '.$this->suffix, new \DateTimeImmutable('-2 weeks'));
            $em->persist($sprint);
        }
        $em->persist(SprintOccurrence::planned($sprint, $task, null));
        $em->flush();

        return $sprint;
    }

    /**
     * No transition API yet: the status is set in the database.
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
