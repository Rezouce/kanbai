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
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 123: any modification of the story points at the sprint closing requires a comment, over
 * HTTP, not only a modification of the total.
 *
 * Initial values of an occurrence: planned story points (initial done) and initial total (initial
 * remaining = initial total - planned). Moving points between done and remaining at constant total
 * is a modification: POST /api/teams/{id}/active-sprint/closing-validation reports
 * "storyPointsModified": true and the violation "comment_required"; POST
 * /api/teams/{id}/active-sprint/closing is refused (422 {"error"}), nothing written. Unchanged
 * values need no comment; a commented modification is accepted and the comment is associated with
 * the occurrence (TASK 053).
 */
final class SprintClosingStoryPointsSplitApiTest extends WebTestCase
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
        $this->loginAs('alice@example.com');
    }

    public function testDoneChangedAtConstantTotalWithoutCommentIsRefused(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $task = $this->persistTask($team, $type, 'Moved', 0, 5.0, TaskStatus::InProgress);
        $this->persistOccurrence($sprint, $task, 3.0);

        // Planned 3 of 5: done 4 + remaining 1 keeps the total of 5.
        $entries = [['taskId' => $task->getId(), 'doneStoryPoints' => 4, 'remainingStoryPoints' => 1]];

        $body = $this->validate($team->getId(), $entries);
        self::assertResponseIsSuccessful();
        self::assertFalse($body['canClose']);
        self::assertSame(5, (int) $body['items'][0]['revisedTotalStoryPoints']);
        self::assertTrue($body['items'][0]['storyPointsModified']);
        self::assertSame(['comment_required'], $body['items'][0]['violations']);

        $this->close($team->getId(), $entries);
        self::assertResponseStatusCodeSame(422);
        self::assertIsString($this->responseJson()['error']);
        $this->assertNothingWritten($sprint);
    }

    public function testRemainingChangedAloneWithoutCommentIsRefused(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $task = $this->persistTask($team, $type, 'Grown', 0, 5.0, TaskStatus::InProgress);
        $this->persistOccurrence($sprint, $task, 3.0);

        // Done as planned (3), remaining 4 instead of 2.
        $entries = [['taskId' => $task->getId(), 'doneStoryPoints' => 3, 'remainingStoryPoints' => 4, 'comment' => '   ']];

        $body = $this->validate($team->getId(), $entries);
        self::assertResponseIsSuccessful();
        self::assertFalse($body['canClose']);
        self::assertTrue($body['items'][0]['storyPointsModified']);
        self::assertSame(['comment_required'], $body['items'][0]['violations']);

        $this->close($team->getId(), $entries);
        self::assertResponseStatusCodeSame(422);
        self::assertIsString($this->responseJson()['error']);
        $this->assertNothingWritten($sprint);
    }

    public function testUnchangedValuesWithoutCommentAreAccepted(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $partial = $this->persistTask($team, $type, 'Partial', 0, 5.0, TaskStatus::InProgress);
        $this->persistOccurrence($sprint, $partial, 3.0);
        $full = $this->persistTask($team, $type, 'Full', 1, 2.0, TaskStatus::Done);
        $this->persistOccurrence($sprint, $full, 2.0);

        $entries = [
            ['taskId' => $partial->getId(), 'doneStoryPoints' => 3, 'remainingStoryPoints' => 2],
            ['taskId' => $full->getId(), 'doneStoryPoints' => 2, 'remainingStoryPoints' => 0],
        ];

        $body = $this->validate($team->getId(), $entries);
        self::assertResponseIsSuccessful();
        self::assertTrue($body['canClose']);
        foreach ($body['items'] as $item) {
            self::assertFalse($item['storyPointsModified']);
            self::assertSame([], $item['violations']);
        }

        $this->close($team->getId(), $entries);
        self::assertResponseIsSuccessful();

        $this->client->jsonRequest('GET', '/api/sprints/'.$sprint->getId().'/closing-comments');
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->responseJson()['items']);
    }

    public function testCommentedModificationIsAcceptedAndLinkedToTheOccurrence(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $task = $this->persistTask($team, $type, 'Moved', 0, 5.0, TaskStatus::InProgress);
        $occurrenceId = $this->persistOccurrence($sprint, $task, 3.0);

        $entries = [['taskId' => $task->getId(), 'doneStoryPoints' => 4, 'remainingStoryPoints' => 1, 'comment' => ' Faster than planned ']];

        $body = $this->validate($team->getId(), $entries);
        self::assertResponseIsSuccessful();
        self::assertTrue($body['canClose']);
        self::assertTrue($body['items'][0]['storyPointsModified']);
        self::assertSame('Faster than planned', $body['items'][0]['comment']);
        self::assertSame([], $body['items'][0]['violations']);

        $this->close($team->getId(), $entries);
        self::assertResponseIsSuccessful();

        $this->client->jsonRequest('GET', '/api/sprints/'.$sprint->getId().'/closing-comments');
        self::assertResponseIsSuccessful();
        $items = $this->responseJson()['items'];
        self::assertCount(1, $items);
        self::assertSame($task->getId(), $items[0]['taskId']);
        self::assertSame(self::document('Faster than planned'), $items[0]['comment']['content']);
        self::assertSame($occurrenceId, $items[0]['comment']['sprintOccurrence']['id']);
        self::assertSame($sprint->getId(), $items[0]['comment']['sprintOccurrence']['sprint']['id']);

        $em = $this->entityManager();
        $em->clear();
        $occurrence = $em->find(SprintOccurrence::class, $occurrenceId);
        self::assertNotNull($occurrence);
        self::assertSame(4.0, $occurrence->getDoneStoryPoints());
        self::assertSame(1.0, $occurrence->getRevisedRemainingStoryPoints());
        self::assertSame(3.0, $occurrence->getPlannedStoryPoints());
        self::assertSame(5.0, $occurrence->getInitialTotalStoryPoints());
    }

    private function assertNothingWritten(Sprint $sprint): void
    {
        $em = $this->entityManager();
        $em->clear();
        self::assertTrue($em->find(Sprint::class, $sprint->getId())?->isActive());
        foreach ($em->getRepository(SprintOccurrence::class)->findBy(['sprint' => $sprint->getId()]) as $occurrence) {
            self::assertNull($occurrence->getDoneStoryPoints());
        }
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
     * @param list<array<string, mixed>> $tasks
     */
    private function close(?int $teamId, array $tasks): void
    {
        $this->client->jsonRequest('POST', '/api/teams/'.$teamId.'/active-sprint/closing', ['tasks' => $tasks, 'confirmed' => true]);
    }

    /**
     * @return array{Team, TaskType}
     */
    private function newTeam(): array
    {
        $em = $this->entityManager();
        $team = new Team('Split team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Split type '.$this->suffix.' '.bin2hex(random_bytes(3)));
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

    private function persistOccurrence(Sprint $sprint, Task $task, ?float $planned): int
    {
        $em = $this->entityManager();
        $sprint = $em->find(Sprint::class, $sprint->getId());
        $task = $em->find(Task::class, $task->getId());
        self::assertNotNull($sprint);
        self::assertNotNull($task);
        $occurrence = SprintOccurrence::planned($sprint, $task, $planned);
        $em->persist($occurrence);
        $em->flush();

        return (int) $occurrence->getId();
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
        $project = new Project('Split project '.$this->suffix.' '.bin2hex(random_bytes(3)));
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
