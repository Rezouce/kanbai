<?php

namespace App\Tests\Functional\TaskDetail;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Comment\Comments;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 070: detail of a task, over HTTP (authenticated; the data the detail panel needs, see
 * frontend/src/components/task/TaskDetail.vue). The contract tested here:
 *
 * GET /api/tasks/{id}
 * - 200: the task JSON of TaskViewFactory (App\Dto\TaskView: id, title, description, dod, project,
 *   team, type, storyPoints, status, backlogPosition, blocked, readyForWork, approvalCount,
 *   requiredApprovals, creator, assignees, createdAt, updatedAt) PLUS:
 *   - "approvals": developer summaries of the developers who approved the task (creator excluded,
 *     as Task::getApprovers() / ReadyForWork), in approval order;
 *   - "comments": comment JSON (CommentView, TASK 030) of the task, oldest first, comments'
 *     attachments included in their own "attachments" key only;
 *   - "attachments": attachment JSON (AttachmentView, TASK 029) of the attachments added directly to
 *     the task (contexts task, description, dod), creation order; "url" downloads the file;
 *   - "blockages": every blockage of the task (blockage JSON of GET /api/tasks/{id}/history),
 *     blockedAt ASC then id;
 *   - "actions": what the current developer may do with the task now, computed from the rules of the
 *     task (never from the UI): {"edit": bool, "statusTargets": list of "todo" | "in_progress" |
 *     "done", "assign": bool, "approve": bool, "withdrawApproval": bool, "block": bool,
 *     "unblock": bool, "changeTeam": bool, "delete": false | "delete" | "archive", "attachments":
 *     bool} ("attachments": add, replace or delete a direct attachment, TASK 152). TASK 175:
 *     "delete" is the outcome of App\Domain\Task\TaskDeletionRule ("delete": physical deletion of a
 *     task that never took part in a sprint, "archive": archiving with a mandatory comment), false
 *     when the deletion is refused (archived, Done or in an active sprint).
 * - 401 anonymous, 404 {"error"} unknown task. Archived tasks are readable.
 *
 * The sprint history ("L'historique des sprints est consultable") is served by GET
 * /api/tasks/{id}/history (TASK 056, see TaskHistoryApiTest); this test checks it is reachable for
 * the task the detail panel shows.
 */
final class TaskDetailApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';
    private const string DATE = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}\+00:00$/';
    private const array DETAIL_KEYS = [
        'id', 'title', 'description', 'dod', 'project', 'team', 'type', 'storyPoints', 'status',
        'backlogPosition', 'blocked', 'readyForWork', 'approvalCount', 'requiredApprovals', 'creator',
        'assignees', 'createdAt', 'updatedAt', 'approvals', 'comments', 'attachments', 'blockages', 'actions',
    ];
    private const array ACTION_KEYS = [
        'edit', 'statusTargets', 'assign', 'approve', 'withdrawApproval', 'block', 'unblock', 'changeTeam', 'delete', 'attachments',
    ];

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

    public function testAnonymousIsRejected(): void
    {
        $this->client->jsonRequest('GET', '/api/tasks/1');

        self::assertResponseStatusCodeSame(401);
    }

    public function testUnknownTaskIsNotFound(): void
    {
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('GET', '/api/tasks/999999999');

        self::assertResponseStatusCodeSame(404);
        self::assertIsString($this->responseJson()['error']);
        // TASK 188: machine code translated by the frontend.
        self::assertSame('task_not_found', $this->responseJson()['code'] ?? null);
    }

    public function testShowsTitleRichContentProjectTeamTypeStoryPointsAndAssignees(): void
    {
        $task = $this->persistTask(
            status: TaskStatus::InProgress,
            sprint: 'active',
            requiredApprovals: 1,
            approvers: [$this->bob],
            assignees: [$this->bob],
        );
        $this->loginAs('alice@example.com');

        $body = $this->show($task);

        foreach (self::DETAIL_KEYS as $key) {
            self::assertArrayHasKey($key, $body, 'Missing key "'.$key.'" in the task detail.');
        }
        self::assertSame($task->getId(), $body['id']);
        self::assertSame('Detail task', $body['title']);
        self::assertSame(self::document('Rich description'), $body['description']);
        self::assertSame(self::document('Rich DoD'), $body['dod']);
        self::assertSame(['id' => $task->getProject()->getId(), 'name' => $task->getProject()->getName()], $body['project']);
        self::assertSame(['id' => $task->getTeam()->getId(), 'name' => $task->getTeam()->getName()], $body['team']);
        self::assertSame(['id' => $task->getType()->getId(), 'name' => $task->getType()->getName()], $body['type']);
        self::assertEquals(5.0, $body['storyPoints']);
        self::assertSame('in_progress', $body['status']);
        self::assertMatchesRegularExpression(self::DATE, $body['createdAt']);
        self::assertMatchesRegularExpression(self::DATE, $body['updatedAt']);
        self::assertCount(1, $body['assignees']);
        self::assertSame($this->bob->getId(), $body['assignees'][0]['id']);
        self::assertSame('Bob', $body['assignees'][0]['name']);
    }

    public function testShowsApprovalsAndTheReadyForWorkTag(): void
    {
        $task = $this->persistTask(status: TaskStatus::ToDo, sprint: 'none', requiredApprovals: 1);
        $this->loginAs('alice@example.com');

        $body = $this->show($task);
        self::assertFalse($body['readyForWork']);
        self::assertFalse($body['blocked']);
        self::assertSame(0, $body['approvalCount']);
        self::assertSame(1, $body['requiredApprovals']);
        self::assertSame([], $body['approvals']);

        $this->updateTask($task, fn (Task $t) => $t->approve($this->managed($this->bob)));

        $body = $this->show($task);
        self::assertTrue($body['readyForWork']);
        self::assertSame(1, $body['approvalCount']);
        self::assertCount(1, $body['approvals']);
        self::assertSame($this->bob->getId(), $body['approvals'][0]['id']);
        self::assertSame('Bob', $body['approvals'][0]['name']);
        self::assertArrayHasKey('avatar', $body['approvals'][0]);
    }

    /**
     * TASK 195: an approval row of the creator (legacy data, manual insertion, restore; Task::approve()
     * refuses it) is counted neither in "approvalCount" nor in "readyForWork", nor listed in
     * "approvals": the counter follows the rule of ReadyForWork, in the detail and in task lists.
     */
    public function testAnApprovalOfTheCreatorInsertedInDatabaseIsNeverCounted(): void
    {
        $task = $this->persistTask(status: TaskStatus::ToDo, sprint: 'none', requiredApprovals: 2, approvers: [$this->bob]);
        $this->insertApprovalRow($task, $this->alice);
        $this->loginAs('alice@example.com');

        $body = $this->show($task);

        self::assertSame(1, $body['approvalCount'], 'The approval of the creator must not be counted.');
        self::assertSame(2, $body['requiredApprovals']);
        self::assertFalse($body['readyForWork']);
        self::assertSame([$this->bob->getId()], array_column($body['approvals'], 'id'));

        $this->client->jsonRequest('GET', '/api/teams/'.$task->getTeam()->getId().'/backlog');
        self::assertResponseIsSuccessful();
        $items = array_values(array_filter($this->responseJson()['items'], static fn (array $item): bool => $item['id'] === $task->getId()));
        self::assertCount(1, $items);
        self::assertSame(1, $items[0]['approvalCount'], 'The backlog counts approvals like the detail.');
        self::assertFalse($items[0]['readyForWork']);
    }

    public function testAnApprovalOfTheCreatorAloneDoesNotSatisfyOneRequiredApproval(): void
    {
        $task = $this->persistTask(status: TaskStatus::ToDo, sprint: 'none', requiredApprovals: 1);
        $this->insertApprovalRow($task, $this->alice);
        $this->loginAs('alice@example.com');

        $body = $this->show($task);

        self::assertSame(0, $body['approvalCount'], 'The detail must not show "1 / 1" for a task that is not ready.');
        self::assertFalse($body['readyForWork']);
        self::assertSame([], $body['approvals']);
    }

    public function testShowsTheBlockedTagAndTheBlockageHistory(): void
    {
        $task = $this->persistTask(status: TaskStatus::InProgress, sprint: 'active', requiredApprovals: 0);
        $this->updateTask($task, function (Task $t): void {
            $alice = $this->managed($this->alice);
            $t->block($alice, 'First blockage');
            $t->unblock($alice);
            $t->block($alice, 'Second blockage');
        });
        $this->loginAs('alice@example.com');

        $body = $this->show($task);

        self::assertTrue($body['blocked']);
        self::assertFalse($body['readyForWork'], 'A blocked task is never ready for work.');
        self::assertCount(2, $body['blockages']);
        [$first, $second] = $body['blockages'];
        self::assertSame(['id', 'comment', 'blockedAt', 'blockedBy', 'unblockedAt', 'unblockedBy'], array_keys($first));
        self::assertSame('First blockage', $first['comment']);
        self::assertMatchesRegularExpression(self::DATE, $first['blockedAt']);
        self::assertSame($this->alice->getId(), $first['blockedBy']['id']);
        self::assertMatchesRegularExpression(self::DATE, (string) $first['unblockedAt']);
        self::assertSame($this->alice->getId(), $first['unblockedBy']['id']);
        self::assertSame('Second blockage', $second['comment']);
        self::assertNull($second['unblockedAt']);
        self::assertNull($second['unblockedBy']);
    }

    public function testCommentsAreListedOldestFirstWithTheirOwnAttachments(): void
    {
        $task = $this->persistTask(status: TaskStatus::ToDo, sprint: 'none');
        $comments = static::getContainer()->get(Comments::class);
        $first = $comments->add($this->managedTask($task), $this->managed($this->alice), self::document('First comment'));
        $second = $comments->add($this->managedTask($task), $this->managed($this->bob), self::document('Second comment'));
        static::getContainer()->get(AttachmentStorage::class)->storeForComment($first, $this->managed($this->bob), 'logs.txt', 'some logs');
        $this->entityManager()->clear();
        $this->loginAs('alice@example.com');

        $body = $this->show($task);

        self::assertCount(2, $body['comments']);
        self::assertSame([$first->getId(), $second->getId()], array_map(static fn (array $c): int => $c['id'], $body['comments']));
        self::assertSame(
            ['id', 'author', 'content', 'attachments', 'sprintOccurrence', 'createdAt', 'updatedAt'],
            array_keys($body['comments'][0]),
        );
        self::assertSame(self::document('First comment'), $body['comments'][0]['content']);
        self::assertSame('Alice', $body['comments'][0]['author']['name']);
        self::assertCount(1, $body['comments'][0]['attachments']);
        self::assertSame('logs.txt', $body['comments'][0]['attachments'][0]['originalName']);
        self::assertSame('Bob', $body['comments'][1]['author']['name']);
        self::assertSame([], $body['comments'][1]['attachments']);
        self::assertSame([], $body['attachments'], 'Comment attachments are not direct attachments of the task.');
    }

    public function testAttachmentsAreAccessibleFromTheDetail(): void
    {
        $task = $this->persistTask(status: TaskStatus::ToDo, sprint: 'none');
        $storage = static::getContainer()->get(AttachmentStorage::class);
        $notes = $storage->storeForTask($this->managedTask($task), $this->managed($this->bob), 'notes.txt', "Some notes\n");
        $schema = $storage->storeForDescription($this->managedTask($task), $this->managed($this->bob), 'schema.txt', 'schema');
        $this->entityManager()->clear();
        $this->loginAs('alice@example.com');

        $body = $this->show($task);

        self::assertSame([$notes->getId(), $schema->getId()], array_map(static fn (array $a): int => $a['id'], $body['attachments']));
        $first = $body['attachments'][0];
        self::assertSame(['id', 'originalName', 'mimeType', 'size', 'context', 'uploadedBy', 'createdAt', 'url'], array_keys($first));
        self::assertSame('notes.txt', $first['originalName']);
        self::assertSame('task', $first['context']);
        self::assertSame('Bob', $first['uploadedBy']['name']);
        self::assertSame('/api/attachments/'.$notes->getId(), $first['url']);

        $this->client->request('GET', $first['url']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame("Some notes\n", $this->client->getInternalResponse()->getContent());
    }

    public function testSprintHistoryOfTheTaskIsReachable(): void
    {
        $task = $this->persistTask(status: TaskStatus::Done, sprint: 'closed');
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('GET', '/api/tasks/'.$task->getId().'/history');

        self::assertResponseIsSuccessful();
        $body = $this->responseJson();
        self::assertCount(1, $body['sprints']);
        self::assertSame(1, $body['sprints'][0]['sprint']['number']);
        self::assertNotNull($body['sprints'][0]['sprint']['endedAt']);
    }

    public function testActionsOfABacklogTask(): void
    {
        $task = $this->persistTask(status: TaskStatus::ToDo, sprint: 'none');
        $this->loginAs('alice@example.com');

        $actions = $this->show($task)['actions'];

        self::assertSame(self::ACTION_KEYS, array_keys($actions));
        self::assertTrue($actions['edit']);
        self::assertSame([], $actions['statusTargets'], 'TASK 119: a backlog task cannot change status (it stays To do).');
        self::assertTrue($actions['assign']);
        self::assertFalse($actions['approve'], 'The creator cannot approve the task.');
        self::assertFalse($actions['withdrawApproval']);
        self::assertFalse($actions['block'], 'Only a task of an active sprint can be blocked.');
        self::assertFalse($actions['unblock']);
        self::assertTrue($actions['changeTeam']);
        self::assertSame('delete', $actions['delete'], 'TASK 175: a task that never took part in a sprint is deleted physically.');
        self::assertTrue($actions['attachments']);
    }

    /**
     * TASK 175: the frontend no longer recomputes the archiving rule from the history; the detail
     * says it (TaskDeletionRule).
     */
    public function testATaskThatTookPartInAClosedSprintIsToBeArchived(): void
    {
        $task = $this->persistTask(status: TaskStatus::InProgress, sprint: 'closed');
        $this->loginAs('alice@example.com');

        self::assertSame('archive', $this->show($task)['actions']['delete']);
    }

    public function testAToDoTaskOfTheActiveSprintCanBeStarted(): void
    {
        $task = $this->persistTask(status: TaskStatus::ToDo, sprint: 'active');
        $this->loginAs('alice@example.com');

        self::assertSame(['in_progress'], $this->show($task)['actions']['statusTargets']);
    }

    public function testActionsOfATaskInActiveSprintAreLocked(): void
    {
        $task = $this->persistTask(status: TaskStatus::InProgress, sprint: 'active', creator: $this->bob);
        $this->loginAs('alice@example.com');

        $actions = $this->show($task)['actions'];

        self::assertFalse($actions['edit'], 'A task of an active sprint is locked.');
        self::assertFalse($actions['changeTeam']);
        self::assertFalse($actions['delete']);
        self::assertFalse($actions['attachments'], 'The attachments of a task of an active sprint are locked.');
        self::assertSame(['done', 'todo'], $this->sorted($actions['statusTargets']));
        self::assertTrue($actions['block']);
        self::assertFalse($actions['unblock']);
        self::assertTrue($actions['approve'], 'Alice is not the creator and has not approved yet.');
        self::assertFalse($actions['withdrawApproval']);
    }

    public function testActionsOfADoneTaskInActiveSprint(): void
    {
        $task = $this->persistTask(status: TaskStatus::Done, sprint: 'active');
        $this->loginAs('alice@example.com');

        $actions = $this->show($task)['actions'];

        self::assertFalse($actions['edit']);
        self::assertSame(['in_progress', 'todo'], $this->sorted($actions['statusTargets']), 'A Done task of an active sprint can be reopened.');
        self::assertFalse($actions['block'], 'A Done task cannot be blocked.');
        self::assertFalse($actions['delete'], 'A Done task cannot be deleted.');
    }

    public function testActionsOfADoneTaskOutsideActiveSprint(): void
    {
        $task = $this->persistTask(status: TaskStatus::Done, sprint: 'closed');
        $this->loginAs('alice@example.com');

        $actions = $this->show($task)['actions'];

        self::assertSame([], $actions['statusTargets'], 'A Done task outside an active sprint cannot be reopened.');
        self::assertFalse($actions['block']);
        self::assertFalse($actions['delete']);
    }

    public function testActionsOfABlockedTask(): void
    {
        $task = $this->persistTask(status: TaskStatus::InProgress, sprint: 'active', creator: $this->bob);
        $this->updateTask($task, fn (Task $t) => $t->block($this->managed($this->bob), 'Waiting for the API'));
        $this->loginAs('alice@example.com');

        $actions = $this->show($task)['actions'];

        self::assertSame([], $actions['statusTargets'], 'A blocked task cannot change status.');
        self::assertFalse($actions['assign'], 'A blocked task cannot change assignees.');
        self::assertFalse($actions['block'], 'A blocked task cannot be blocked again.');
        self::assertTrue($actions['unblock']);
        self::assertFalse($actions['edit'], 'The active sprint still locks the task.');
        self::assertFalse($actions['delete']);
    }

    public function testActionsOfAnArchivedTask(): void
    {
        $task = $this->persistTask(status: TaskStatus::ToDo, sprint: 'none', creator: $this->bob, archived: true);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('GET', '/api/tasks/'.$task->getId());

        self::assertResponseIsSuccessful();
        $actions = $this->responseJson()['actions'];
        self::assertFalse($actions['delete'], 'An archived task cannot be deleted again.');
        self::assertFalse($actions['approve'], 'An archived task cannot be approved.');
        self::assertFalse($actions['withdrawApproval']);
        self::assertFalse($actions['block']);
    }

    /**
     * TASK 106: archiving is definitive (no restore, out of backlogs and Kanban): an archived task
     * stays readable, but it can neither be edited nor change team, even out of any active sprint.
     */
    public function testAnArchivedTaskOffersNeitherEditionNorTeamChange(): void
    {
        $task = $this->persistTask(status: TaskStatus::ToDo, sprint: 'closed', creator: $this->bob, archived: true);
        $this->loginAs('alice@example.com');

        $actions = $this->show($task)['actions'];

        self::assertFalse($actions['edit'], 'An archived task cannot be edited.');
        self::assertFalse($actions['changeTeam'], 'An archived task cannot change team.');
        self::assertFalse($actions['attachments'], 'An archived task is read only.');
    }

    public function testANonArchivedBacklogTaskStillOffersEditionAndTeamChange(): void
    {
        $task = $this->persistTask(status: TaskStatus::ToDo, sprint: 'closed', creator: $this->bob);
        $this->loginAs('alice@example.com');

        $actions = $this->show($task)['actions'];

        self::assertTrue($actions['edit']);
        self::assertTrue($actions['changeTeam']);
    }

    /**
     * TASK 106: the "edit" action mirrors the editing use case: an actual change of an archived
     * task is refused (409 {"error"}), nothing is written.
     */
    public function testAnArchivedTaskCannotBeEdited(): void
    {
        $task = $this->persistTask(status: TaskStatus::ToDo, sprint: 'closed', creator: $this->bob, archived: true);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Renamed archived task']);

        self::assertResponseStatusCodeSame(409);
        self::assertIsString($this->responseJson()['error'] ?? null);
        $this->entityManager()->clear();
        self::assertSame('Detail task', $this->managedTask($task)->getTitle());
    }

    /**
     * TASK 106: the shareable URL of the detail (/tasks/{id} in the SPA) reads GET /api/tasks/{id}
     * and GET /api/tasks/{id}/history, for any developer, archived tasks of closed sprints included.
     */
    public function testTheDetailAndItsHistoryAreReadableByAnyDeveloperForAnArchivedTaskOfAClosedSprint(): void
    {
        $task = $this->persistTask(status: TaskStatus::InProgress, sprint: 'closed', creator: $this->bob, archived: true);
        $this->loginAs('alice@example.com');

        $detail = $this->show($task);
        self::assertSame($task->getId(), $detail['id']);
        self::assertSame('Detail task', $detail['title']);

        $this->client->jsonRequest('GET', '/api/tasks/'.$task->getId().'/history');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->responseJson()['sprints']);
    }

    /**
     * TASK 152 (TASK 117 lock): a Done task of a closed sprint, out of any active sprint, is frozen.
     * The detail offers none of the actions the use cases refuse with TaskLockedAfterClosingException.
     */
    public function testADoneTaskOfAClosedSprintOffersNoFrozenAction(): void
    {
        $task = $this->persistTask(status: TaskStatus::Done, sprint: 'closed', creator: $this->bob);
        $this->loginAs('alice@example.com');

        $actions = $this->show($task)['actions'];

        self::assertFalse($actions['edit'], 'A Done task of a closed sprint is frozen.');
        self::assertFalse($actions['changeTeam']);
        self::assertFalse($actions['approve'], 'Approvals of a frozen task cannot change.');
        self::assertFalse($actions['withdrawApproval']);
        self::assertFalse($actions['attachments']);
        self::assertFalse($actions['delete']);
    }

    public function testTheApproverOfADoneTaskOfAClosedSprintCannotWithdrawIt(): void
    {
        $task = $this->persistTask(status: TaskStatus::Done, sprint: 'closed', creator: $this->bob, approvers: [$this->alice]);
        $this->loginAs('alice@example.com');

        $actions = $this->show($task)['actions'];

        self::assertFalse($actions['withdrawApproval'], 'Approvals of a frozen task cannot change.');
        self::assertFalse($actions['approve']);
    }

    /**
     * TASK 152: the frozen detail actions match the server, which refuses the change (409).
     */
    public function testADoneTaskOfAClosedSprintIsRefusedToEditAsTheActionsSay(): void
    {
        $task = $this->persistTask(status: TaskStatus::Done, sprint: 'closed', creator: $this->bob);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Renamed frozen task']);

        self::assertResponseStatusCodeSame(409);
    }

    /**
     * TASK 152 (DoD 043): a blocked task out of any active sprint can still be edited, change team
     * and have its direct attachments changed; only status and assignees are frozen by the blockage.
     */
    public function testABlockedTaskOutsideAnActiveSprintCanStillBeEdited(): void
    {
        $task = $this->persistTask(status: TaskStatus::ToDo, sprint: 'none', creator: $this->bob);
        $this->updateTask($task, fn (Task $t) => $t->block($this->managed($this->bob), 'Waiting for the API'));
        $this->loginAs('alice@example.com');

        $detail = $this->show($task);
        $actions = $detail['actions'];

        self::assertTrue($detail['blocked']);
        self::assertTrue($actions['edit'], 'A blocked task out of an active sprint can be edited.');
        self::assertTrue($actions['changeTeam']);
        self::assertTrue($actions['attachments']);
        self::assertFalse($actions['assign']);
        self::assertSame([], $actions['statusTargets']);
    }

    public function testWithdrawApprovalIsOfferedToTheApprover(): void
    {
        $task = $this->persistTask(status: TaskStatus::ToDo, sprint: 'none', creator: $this->bob, approvers: [$this->alice]);
        $this->loginAs('alice@example.com');

        $actions = $this->show($task)['actions'];

        self::assertTrue($actions['withdrawApproval']);
    }

    /**
     * @return array<mixed>
     */
    private function show(Task $task): array
    {
        $this->client->jsonRequest('GET', '/api/tasks/'.$task->getId());
        self::assertResponseIsSuccessful();

        return $this->responseJson();
    }

    /**
     * Fixture: a task in a new team (its association with a new type), in an "active" sprint, a
     * "closed" sprint only, or no sprint. Optionally approved by $approvers, assigned to $assignees,
     * archived. Description "Rich description", DoD "Rich DoD", story points 5.
     *
     * @param list<Developer> $approvers
     * @param list<Developer> $assignees
     */
    private function persistTask(
        TaskStatus $status,
        string $sprint,
        int $requiredApprovals = 0,
        array $approvers = [],
        array $assignees = [],
        ?Developer $creator = null,
        bool $archived = false,
    ): Task {
        $em = $this->entityManager();
        $creator = $this->managed($creator ?? $this->alice);

        $team = new Team('Detail team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Detail type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $project = new Project('Detail project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $association->changeStoryPointsRequired(false);

        $task = new Task('Detail task', $project, $team, $type, $creator);
        $task->setBacklogPosition(0);
        $task->setDescription(self::document('Rich description'));
        $task->setDod(self::document('Rich DoD'));
        $task->setStoryPoints(5.0);
        $task->moveToStatus($status);
        foreach ($approvers as $approver) {
            $task->approve($this->managed($approver));
        }
        foreach ($assignees as $assignee) {
            $task->assign($this->managed($assignee));
        }
        if ($archived) {
            $task->archive($creator, 'Archived for the test');
        }

        foreach ([$team, $type, $project, $association, $task] as $entity) {
            $em->persist($entity);
        }
        if ('none' !== $sprint) {
            $sprintEntity = new Sprint($team, 1, 'Sprint 1 - '.$this->suffix);
            if ('closed' === $sprint) {
                $sprintEntity->close();
            }
            $em->persist($sprintEntity);
            $em->persist(SprintOccurrence::planned($sprintEntity, $task, 5.0));
        }
        $em->flush();
        $em->clear();

        return $task;
    }

    /**
     * @param callable(Task): void $change applied to a freshly loaded task, then flushed
     */
    private function updateTask(Task $task, callable $change): void
    {
        $em = $this->entityManager();
        $managed = $em->find(Task::class, $task->getId());
        self::assertNotNull($managed);
        $change($managed);
        $em->flush();
        $em->clear();
    }

    /**
     * Inserts an approval row directly in database, bypassing Task::approve() (legacy data).
     */
    private function insertApprovalRow(Task $task, Developer $developer): void
    {
        $this->entityManager()->getConnection()->executeStatement(
            'INSERT INTO approval (task_id, developer_id, approved_at) VALUES (?, ?, NOW())',
            [$task->getId(), $developer->getId()],
        );
        $this->entityManager()->clear();
    }

    private function managedTask(Task $task): Task
    {
        $managed = $this->entityManager()->find(Task::class, $task->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function managed(Developer $developer): Developer
    {
        $managed = $this->entityManager()->find(Developer::class, $developer->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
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
