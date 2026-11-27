<?php

namespace App\Tests\Functional\SprintClosingComment;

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
use App\Service\Sprint\SprintClosingRecording;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 053: comment of the story points modifications at the sprint closing, over HTTP.
 *
 * POST /api/teams/{id}/active-sprint/closing-validation (TASK 052)
 * - Each entry accepts an optional "comment" (string or null, plain text); any other type: 422.
 * - Each item gains "storyPointsModified" (bool: revised total != initial total, an empty initial
 *   total counting 0) and "comment" (trimmed, null when empty or blank); violation
 *   "comment_required" (after the other violations) when modified without comment.
 *
 * Comment JSON (CommentViewFactory, TASK 030) gains "sprintOccurrence": null for a regular
 * comment, else {"id", "sprint": {"id", "number", "name"}}: the closing comments appear in
 * GET /api/tasks/{id}/comments (history of the task) with their sprint.
 *
 * GET /api/sprints/{id}/closing-comments (history of the sprint), authenticated
 * - 200 {"sprint": {"id", "number", "name"}, "items": [{"taskId", "comment": comment JSON}]}: the
 *   comments associated with the occurrences of the sprint (CommentRepository::findBySprint()),
 *   in the order of the occurrences. Anonymous 401; unknown sprint 404 {"error"}.
 */
final class SprintClosingCommentApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;
    private Developer $alice;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->register('alice@example.com', 'Alice');
    }

    public function testAnonymousIsRejected(): void
    {
        $this->client->jsonRequest('GET', '/api/sprints/1/closing-comments');

        self::assertResponseStatusCodeSame(401);
    }

    public function testValidationRequiresACommentWhenTheStoryPointsChange(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $changed = $this->persistTask($team, $type, 'Changed', 0, 5.0, TaskStatus::InProgress);
        $this->persistOccurrence($sprint, $changed, 3.0);
        $kept = $this->persistTask($team, $type, 'Kept', 1, 2.0, TaskStatus::Done);
        $this->persistOccurrence($sprint, $kept, 2.0);

        $body = $this->validate($team->getId(), [
            ['taskId' => $changed->getId(), 'doneStoryPoints' => 4, 'remainingStoryPoints' => 3, 'comment' => '  '],
            ['taskId' => $kept->getId(), 'doneStoryPoints' => 2, 'remainingStoryPoints' => 0],
        ]);

        self::assertResponseIsSuccessful();
        self::assertFalse($body['canClose']);
        [$first, $second] = $body['items'];
        self::assertTrue($first['storyPointsModified']);
        self::assertNull($first['comment']);
        self::assertSame(['comment_required'], $first['violations']);
        self::assertFalse($second['storyPointsModified']);
        self::assertNull($second['comment']);
        self::assertSame([], $second['violations']);

        $body = $this->validate($team->getId(), [
            ['taskId' => $changed->getId(), 'doneStoryPoints' => 4, 'remainingStoryPoints' => 3, 'comment' => ' Bigger than expected '],
            ['taskId' => $kept->getId(), 'doneStoryPoints' => 2, 'remainingStoryPoints' => 0, 'comment' => null],
        ]);

        self::assertResponseIsSuccessful();
        self::assertTrue($body['canClose']);
        self::assertSame('Bigger than expected', $body['items'][0]['comment']);
        self::assertSame([], $body['items'][0]['violations']);

        $this->validate($team->getId(), [
            ['taskId' => $changed->getId(), 'doneStoryPoints' => 4, 'remainingStoryPoints' => 3, 'comment' => 12],
        ]);
        self::assertResponseStatusCodeSame(422);
        $this->validate($team->getId(), [
            ['taskId' => $changed->getId(), 'doneStoryPoints' => 4, 'remainingStoryPoints' => 3, 'comment' => ['text']],
        ]);
        self::assertResponseStatusCodeSame(422);
    }

    /**
     * A task added during the sprint has no planned story points: a gap with its initial total is
     * expected, the closing does not require a comment for it (still accepted when given).
     */
    public function testValidationDoesNotRequireACommentForATaskAddedDuringTheSprint(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $planned = $this->persistTask($team, $type, 'Planned', 0, 5.0, TaskStatus::InProgress);
        $this->persistOccurrence($sprint, $planned, 3.0);
        $added = $this->persistTask($team, $type, 'Added', 1, 2.0, TaskStatus::InProgress);
        $this->persistAddedOccurrence($sprint, $added);

        $body = $this->validate($team->getId(), [
            ['taskId' => $planned->getId(), 'doneStoryPoints' => 4, 'remainingStoryPoints' => 3],
            ['taskId' => $added->getId(), 'doneStoryPoints' => 4, 'remainingStoryPoints' => 3],
        ]);

        self::assertResponseIsSuccessful();
        [$first, $second] = $body['items'];
        self::assertSame(['comment_required'], $first['violations']);
        self::assertTrue($second['addedAfterStart']);
        self::assertTrue($second['storyPointsModified']);
        self::assertSame([], $second['violations']);

        $body = $this->validate($team->getId(), [
            ['taskId' => $planned->getId(), 'doneStoryPoints' => 4, 'remainingStoryPoints' => 3, 'comment' => 'Bigger'],
            ['taskId' => $added->getId(), 'doneStoryPoints' => 4, 'remainingStoryPoints' => 3],
        ]);

        self::assertResponseIsSuccessful();
        self::assertTrue($body['canClose']);
        self::assertNull($body['items'][1]['comment']);
    }

    /**
     * A task in the sprint from its start but without planned story points (nor estimate): there
     * was no commitment to compare with, no comment is required either.
     */
    public function testValidationDoesNotRequireACommentForAPlannedTaskWithoutPlannedStoryPoints(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $unestimated = $this->persistTask($team, $type, 'Unestimated', 0, null, TaskStatus::ToDo);
        $this->persistOccurrence($sprint, $unestimated, null);

        $body = $this->validate($team->getId(), [
            ['taskId' => $unestimated->getId(), 'doneStoryPoints' => 0, 'remainingStoryPoints' => 5],
        ]);

        self::assertResponseIsSuccessful();
        self::assertTrue($body['canClose']);
        self::assertFalse($body['items'][0]['addedAfterStart']);
        self::assertTrue($body['items'][0]['storyPointsModified']);
        self::assertSame([], $body['items'][0]['violations']);
    }

    public function testClosingCommentsAppearInTheHistoryOfTheTaskAndOfTheSprint(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $changed = $this->persistTask($team, $type, 'Changed', 0, 5.0, TaskStatus::InProgress);
        $this->persistOccurrence($sprint, $changed, 3.0);
        $kept = $this->persistTask($team, $type, 'Kept', 1, 2.0, TaskStatus::Done);
        $this->persistOccurrence($sprint, $kept, 2.0);
        $other = $this->persistTask($team, $type, 'Other', 2, 1.0, TaskStatus::InProgress);
        $this->persistOccurrence($sprint, $other, 1.0);

        // A regular comment first, then the closing.
        $this->client->jsonRequest('POST', '/api/tasks/'.$changed->getId().'/comments', ['content' => self::document('Regular')]);
        self::assertResponseStatusCodeSame(201);
        $this->record($team, [
            (int) $changed->getId() => ['done' => 4.0, 'remaining' => 3.0, 'comment' => 'Bigger than expected'],
            (int) $kept->getId() => ['done' => 2.0, 'remaining' => 0.0],
            (int) $other->getId() => ['done' => 0.0, 'remaining' => 2.0, 'comment' => 'Not started'],
        ]);

        $this->client->jsonRequest('GET', '/api/tasks/'.$changed->getId().'/comments');
        self::assertResponseIsSuccessful();
        $comments = $this->responseJson();
        self::assertCount(2, $comments);
        self::assertNull($comments[0]['sprintOccurrence']);
        self::assertSame(self::document('Regular'), $comments[0]['content']);
        self::assertSame(self::document('Bigger than expected'), $comments[1]['content']);
        self::assertSame($this->alice->getId(), $comments[1]['author']['id']);
        self::assertIsInt($comments[1]['sprintOccurrence']['id']);
        self::assertSame(
            ['id' => $sprint->getId(), 'number' => 1, 'name' => $sprint->getName()],
            $comments[1]['sprintOccurrence']['sprint'],
        );

        $this->client->jsonRequest('GET', '/api/sprints/'.$sprint->getId().'/closing-comments');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $body = $this->responseJson();
        self::assertSame(['id' => $sprint->getId(), 'number' => 1, 'name' => $sprint->getName()], $body['sprint']);
        self::assertSame([$changed->getId(), $other->getId()], array_map(static fn (array $item): int => $item['taskId'], $body['items']));
        self::assertSame($comments[1]['id'], $body['items'][0]['comment']['id']);
        self::assertSame(self::document('Not started'), $body['items'][1]['comment']['content']);
        self::assertSame($comments[1]['sprintOccurrence'], $body['items'][0]['comment']['sprintOccurrence']);
    }

    public function testUnknownSprint(): void
    {
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('GET', '/api/sprints/999999999/closing-comments');

        self::assertResponseStatusCodeSame(404);
        self::assertIsString($this->responseJson()['error']);
    }

    public function testSprintWithoutClosingComment(): void
    {
        $this->loginAs('alice@example.com');
        [$team] = $this->newTeam();
        $sprint = $this->persistSprint($team);

        $this->client->jsonRequest('GET', '/api/sprints/'.$sprint->getId().'/closing-comments');

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->responseJson()['items']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    }

    /**
     * @param array<int, array{done: ?float, remaining: ?float, comment?: ?string}> $entries
     */
    private function record(Team $team, array $entries): void
    {
        $em = $this->entityManager();
        $author = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($author);
        /** @var SprintClosingRecording $recording */
        $recording = static::getContainer()->get('test.'.SprintClosingRecording::class);
        $em->wrapInTransaction(static fn () => $recording->record((int) $team->getId(), $entries, $author));
        $em->clear();
    }

    /**
     * @param list<array<string, mixed>> $tasks
     *
     * @return array<mixed>
     */
    private function validate(?int $teamId, array $tasks): array
    {
        $this->client->jsonRequest('POST', '/api/teams/'.$teamId.'/active-sprint/closing-validation', ['tasks' => $tasks]);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        return $this->responseJson();
    }

    /**
     * @return array{Team, TaskType}
     */
    private function newTeam(): array
    {
        $em = $this->entityManager();
        $team = new Team('Closing comment team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Closing comment type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired(false);
        $em->persist($team);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

        return [$team, $type];
    }

    private function persistSprint(Team $team): Sprint
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        self::assertNotNull($team);
        $sprint = new Sprint($team, 1, 'Sprint 1 - '.$team->getName(), new \DateTimeImmutable('-3 days'));
        $em->persist($sprint);
        $em->flush();

        return $sprint;
    }

    private function persistOccurrence(Sprint $sprint, Task $task, ?float $planned): void
    {
        $em = $this->entityManager();
        $sprint = $em->find(Sprint::class, $sprint->getId());
        $task = $em->find(Task::class, $task->getId());
        self::assertNotNull($sprint);
        self::assertNotNull($task);
        $em->persist(SprintOccurrence::planned($sprint, $task, $planned));
        $em->flush();
    }

    private function persistAddedOccurrence(Sprint $sprint, Task $task): void
    {
        $em = $this->entityManager();
        $sprint = $em->find(Sprint::class, $sprint->getId());
        $task = $em->find(Task::class, $task->getId());
        self::assertNotNull($sprint);
        self::assertNotNull($task);
        $em->persist(SprintOccurrence::addedDuringSprint($sprint, $task));
        $em->flush();
    }

    private function persistTask(Team $team, TaskType $type, string $title, int $position, ?float $storyPoints, TaskStatus $status): Task
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        $type = $em->find(TaskType::class, $type->getId());
        $creator = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($team);
        self::assertNotNull($type);
        self::assertNotNull($creator);
        $project = new Project('Closing comment project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task($title, $project, $team, $type, $creator);
        $task->setBacklogPosition($position);
        $task->setStoryPoints($storyPoints);
        $task->moveToStatus($status);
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
