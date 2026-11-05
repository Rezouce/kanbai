<?php

namespace App\Tests\Functional\TaskEditing;

use App\Entity\Attachment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use App\Tests\Functional\TaskViewComparisonTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 027: editing the title, description and DoD of a task through the API, and rich text
 * validation at creation.
 *
 * - PATCH /api/tasks/{id} (authenticated) JSON {"title"?, "description"?, "dod"?} -> 200 the task
 *   JSON (same shape as GET /api/tasks/{id}, see TASK 026). An absent key leaves the field
 *   unchanged; null clears description / dod. Title trimmed, 1..255 chars. description / dod are
 *   TipTap JSON documents validated by App\Service\RichText\RichTextValidator (images and
 *   attachments must belong to the task, in the description resp. DoD context) and stored
 *   exactly as given. Invalid -> 422 {"error"} (or the #[MapRequestPayload] 422 for a malformed
 *   body), nothing changed. Unknown task -> 404 {"error"}. Anonymous -> 401.
 * - POST /api/tasks validates description / dod the same way: invalid -> 422, nothing created.
 *   A new task has no attachment yet, so any image / attachment node is refused.
 * - The DoD is part of the task detail JSON ("dod").
 */
final class TaskEditingApiTest extends WebTestCase
{
    use TaskViewComparisonTrait;

    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ---------------------------------------------------------------- access

    public function testAnonymousEditIsRejected(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask('Fix login', $alice);

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => 'Hacked']);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame('Fix login', $this->connection()->fetchOne('SELECT title FROM task WHERE id = ?', [$task->getId()]));
    }

    public function testUnknownTaskIs404(): void
    {
        $this->register('alice@example.com', 'Alice');
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/2147483647', ['title' => 'Anything']);

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $this->responseJson());
    }

    // ---------------------------------------------------------------- editing

    public function testEditsTheTitleOnlyAndReturnsTheTaskDetail(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask('Fix login', $alice, self::doc('Old description'), self::doc('Old DoD'));
        $this->register('bob@example.com', 'Bob');
        $this->loginAs('bob@example.com');

        $json = $this->patch($task, ['title' => "  Fix the login page \n"]);

        self::assertSame($task->getId(), $json['id']);
        self::assertSame('Fix the login page', $json['title']);
        self::assertSame(self::doc('Old description'), $json['description']);
        self::assertSame(self::doc('Old DoD'), $json['dod']);
        $this->assertSameAsDetail($task, $json);
        $this->assertStored($task, 'Fix the login page', self::doc('Old description'), self::doc('Old DoD'));
    }

    public function testRichDescriptionAndDodRoundTripExactly(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask('Fix login', $alice);
        $this->loginAs('alice@example.com');
        $description = ['type' => 'doc', 'content' => [
            ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Context']]],
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'Users ', 'marks' => [['type' => 'bold']]],
                ['type' => 'text', 'text' => 'cannot', 'marks' => [['type' => 'italic'], ['type' => 'underline']]],
                ['type' => 'text', 'text' => ' log in'],
                ['type' => 'hardBreak'],
                ['type' => 'text', 'text' => 'see the ticket', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://tracker.example.com/42', 'target' => '_blank', 'rel' => 'noopener noreferrer nofollow', 'class' => null]]]],
            ]],
            ['type' => 'bulletList', 'content' => [
                ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Chrome']]]]],
                ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Firefox', 'marks' => [['type' => 'strike']]]]]]],
            ]],
            ['type' => 'blockquote', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'It worked yesterday.']]]]],
            ['type' => 'horizontalRule'],
            ['type' => 'paragraph'],
        ]];
        $dod = ['type' => 'doc', 'content' => [
            ['type' => 'orderedList', 'attrs' => ['start' => 1], 'content' => [
                ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'php bin/phpunit', 'marks' => [['type' => 'code']]], ['type' => 'text', 'text' => ' passes']]]]],
            ]],
            ['type' => 'codeBlock', 'attrs' => ['language' => null], 'content' => [['type' => 'text', 'text' => "curl -s /api/health\n# {\"status\":\"ok\"}"]]],
        ]];

        $json = $this->patch($task, ['description' => $description, 'dod' => $dod]);

        self::assertSame('Fix login', $json['title']);
        self::assertSame($description, $json['description']);
        self::assertSame($dod, $json['dod']);
        $this->assertSameAsDetail($task, $json);
        $this->assertStored($task, 'Fix login', $description, $dod);
    }

    public function testAbsentKeysAreUnchanged(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask('Fix login', $alice, self::doc('Old description'), self::doc('Old DoD'));
        $this->loginAs('alice@example.com');

        $json = $this->patch($task, ['dod' => self::doc('New DoD')]);

        self::assertSame(self::doc('Old description'), $json['description']);
        self::assertSame(self::doc('New DoD'), $json['dod']);
        $this->assertStored($task, 'Fix login', self::doc('Old description'), self::doc('New DoD'));

        $json = $this->patch($task, []);

        self::assertSame('Fix login', $json['title']);
        $this->assertStored($task, 'Fix login', self::doc('Old description'), self::doc('New DoD'));
    }

    public function testNullClearsTheDescriptionAndTheDod(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask('Fix login', $alice, self::doc('Old description'), self::doc('Old DoD'));
        $this->loginAs('alice@example.com');

        $json = $this->patch($task, ['description' => null]);

        self::assertNull($json['description']);
        self::assertSame(self::doc('Old DoD'), $json['dod']);
        $this->assertStored($task, 'Fix login', null, self::doc('Old DoD'));

        $json = $this->patch($task, ['dod' => null]);

        self::assertNull($json['dod']);
        $this->assertStored($task, 'Fix login', null, null);
    }

    public function testKeepsAnImageOfTheTaskDescription(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask('Fix login', $alice);
        $image = $this->persistAttachment(Attachment::forDescription($this->managedTask($task), $this->managed($alice), 'screen.png', 'image/png', 10, $this->key()));
        $this->loginAs('alice@example.com');
        $description = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'The error:']]],
            ['type' => 'image', 'attrs' => ['attachmentId' => $image->getId(), 'alt' => 'Login error', 'title' => null]],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'after the image']]],
        ]];

        $json = $this->patch($task, ['description' => $description]);

        self::assertSame($description, $json['description']);
        $this->assertSameAsDetail($task, $json);
        $this->assertStored($task, 'Fix login', $description, null);
    }

    public function testKeepsAnImageOfTheTaskDod(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask('Fix login', $alice);
        $image = $this->persistAttachment(Attachment::forDod($this->managedTask($task), $this->managed($alice), 'expected.png', 'image/png', 10, $this->key()));
        $this->loginAs('alice@example.com');
        $dod = ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['attachmentId' => $image->getId()]]]];

        $json = $this->patch($task, ['dod' => $dod]);

        self::assertSame($dod, $json['dod']);
        $this->assertStored($task, 'Fix login', null, $dod);
    }

    // ---------------------------------------------------------------- refusals

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidTitles(): iterable
    {
        yield 'blank' => ["  \n "];
        yield 'empty' => [''];
        yield 'too long' => [str_repeat('a', 256)];
    }

    #[DataProvider('invalidTitles')]
    public function testAnInvalidTitleChangesNothing(mixed $title): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask('Fix login', $alice, self::doc('Old description'));
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['title' => $title, 'description' => self::doc('New description')]);

        self::assertResponseStatusCodeSame(422);
        $this->assertStored($task, 'Fix login', self::doc('Old description'), null);
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function invalidRichText(): iterable
    {
        $javascriptLink = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'click', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]]],
        ]]]];
        $unknownNode = ['type' => 'doc', 'content' => [['type' => 'iframe', 'attrs' => ['src' => 'https://evil.example']]]];
        $unknownMark = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'x', 'marks' => [['type' => 'fontFamily']]]]]]];
        $notADoc = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'x']]];
        $rawHtml = ['type' => 'doc', 'content' => ['<img src=x onerror=alert(1)>']];

        yield 'description javascript link' => ['description', $javascriptLink];
        yield 'description unknown node' => ['description', $unknownNode];
        yield 'description unknown mark' => ['description', $unknownMark];
        yield 'description not a doc' => ['description', $notADoc];
        yield 'description raw html node' => ['description', $rawHtml];
        yield 'description html string' => ['description', '<p>Hello</p>'];
        yield 'dod javascript link' => ['dod', $javascriptLink];
        yield 'dod unknown node' => ['dod', $unknownNode];
        yield 'dod not a doc' => ['dod', $notADoc];
        yield 'dod html string' => ['dod', '<p>Hello</p>'];
    }

    #[DataProvider('invalidRichText')]
    public function testInvalidRichTextChangesNothing(string $field, mixed $value): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask('Fix login', $alice, self::doc('Old description'), self::doc('Old DoD'));
        $this->loginAs('alice@example.com');
        $payload = ['title' => 'New title', 'description' => self::doc('New description'), 'dod' => self::doc('New DoD')];
        $payload[$field] = $value;

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), $payload);

        self::assertResponseStatusCodeSame(422);
        $this->assertStored($task, 'Fix login', self::doc('Old description'), self::doc('Old DoD'));
    }

    public function testInvalidRichTextReturnsAnErrorMessage(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask('Fix login', $alice);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), ['description' => ['type' => 'doc', 'content' => [['type' => 'script', 'text' => 'alert(1)']]]]);

        self::assertResponseStatusCodeSame(422);
        $json = $this->responseJson();
        self::assertArrayHasKey('error', $json);
        self::assertIsString($json['error']);
        self::assertNotSame('', $json['error']);
    }

    public function testRefusesAnImageOfAnotherTask(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask('Fix login', $alice);
        $otherTask = $this->persistTask('Other task', $alice);
        $image = $this->persistAttachment(Attachment::forDescription($this->managedTask($otherTask), $this->managed($alice), 'screen.png', 'image/png', 10, $this->key()));
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), [
            'description' => ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['attachmentId' => $image->getId()]]]],
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $this->responseJson());
        $this->assertStored($task, 'Fix login', null, null);
    }

    public function testRefusesADescriptionImageInTheDod(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask('Fix login', $alice);
        $image = $this->persistAttachment(Attachment::forDescription($this->managedTask($task), $this->managed($alice), 'screen.png', 'image/png', 10, $this->key()));
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), [
            'dod' => ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['attachmentId' => $image->getId()]]]],
        ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertStored($task, 'Fix login', null, null);
    }

    // ---------------------------------------------------------------- creation (POST /api/tasks)

    public function testCreationRefusesInvalidRichText(): void
    {
        $this->register('alice@example.com', 'Alice');
        [$team, $type, $project] = $this->creationFixtures();
        $this->loginAs('alice@example.com');
        $invalid = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'click', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]]],
        ]]]];
        $base = ['title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId()];

        $this->client->jsonRequest('POST', '/api/tasks', $base + ['description' => $invalid]);
        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $this->responseJson());

        $this->client->jsonRequest('POST', '/api/tasks', $base + ['dod' => ['type' => 'doc', 'content' => [['type' => 'video']]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $this->responseJson());

        self::assertSame(0, $this->countTasks($team));
    }

    public function testCreationRefusesImagesAndAttachments(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        [$team, $type, $project] = $this->creationFixtures();
        $otherTask = $this->persistTask('Other task', $alice);
        $image = $this->persistAttachment(Attachment::forDescription($this->managedTask($otherTask), $this->managed($alice), 'screen.png', 'image/png', 10, $this->key()));
        $this->loginAs('alice@example.com');
        $base = ['title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId()];

        $this->client->jsonRequest('POST', '/api/tasks', $base + ['description' => ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['attachmentId' => $image->getId()]]]]]);
        self::assertResponseStatusCodeSame(422);

        $this->client->jsonRequest('POST', '/api/tasks', $base + ['dod' => ['type' => 'doc', 'content' => [['type' => 'attachment', 'attrs' => ['attachmentId' => $image->getId(), 'name' => 'screen.png']]]]]);
        self::assertResponseStatusCodeSame(422);

        self::assertSame(0, $this->countTasks($team));
    }

    public function testCreationAcceptsValidRichTextAndTheDodIsInTheDetail(): void
    {
        $this->register('alice@example.com', 'Alice');
        [$team, $type, $project] = $this->creationFixtures();
        $this->loginAs('alice@example.com');
        $dod = ['type' => 'doc', 'content' => [['type' => 'bulletList', 'content' => [
            ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'An agent can run ', 'marks' => [['type' => 'italic']]], ['type' => 'text', 'text' => 'php bin/phpunit', 'marks' => [['type' => 'code']]]]]]],
        ]]]];

        $this->client->jsonRequest('POST', '/api/tasks', [
            'title' => 'Fix login', 'teamId' => $team->getId(), 'typeId' => $type->getId(), 'projectId' => $project->getId(),
            'description' => self::doc('Users cannot log in.'), 'dod' => $dod,
        ]);

        self::assertResponseStatusCodeSame(201);
        $id = $this->responseJson()['id'];
        $this->client->request('GET', '/api/tasks/'.$id);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::doc('Users cannot log in.'), $this->responseJson()['description']);
        self::assertSame($dod, $this->responseJson()['dod']);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array<string, mixed>
     */
    private static function doc(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<mixed>
     */
    private function patch(Task $task, array $payload): array
    {
        $this->client->jsonRequest('PATCH', '/api/tasks/'.$task->getId(), $payload);
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        return $this->responseJson();
    }

    /**
     * @param array<mixed> $patchResponse
     */
    private function assertSameAsDetail(Task $task, array $patchResponse): void
    {
        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);
        self::assertTaskViewSameAsDetail($patchResponse, $this->responseJson());
    }

    /**
     * @param array<string, mixed>|null $description
     * @param array<string, mixed>|null $dod
     */
    private function assertStored(Task $task, string $title, ?array $description, ?array $dod): void
    {
        $row = $this->connection()->fetchAssociative('SELECT title, description, dod FROM task WHERE id = ?', [$task->getId()]);
        self::assertIsArray($row);
        self::assertSame($title, $row['title']);
        self::assertSame($description, null === $row['description'] ? null : json_decode((string) $row['description'], true, flags: \JSON_THROW_ON_ERROR));
        self::assertSame($dod, null === $row['dod'] ? null : json_decode((string) $row['dod'], true, flags: \JSON_THROW_ON_ERROR));

        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);
        $json = $this->responseJson();
        self::assertSame($title, $json['title']);
        self::assertSame($description, $json['description']);
        self::assertSame($dod, $json['dod']);
    }

    /**
     * @return array{Team, TaskType, Project}
     */
    private function creationFixtures(): array
    {
        $team = new Team('Core '.$this->suffix);
        $type = new TaskType('Feature '.$this->suffix);
        $project = new Project('Website '.$this->suffix);
        $this->entityManager()->persist($team);
        $this->entityManager()->persist($type);
        $this->entityManager()->persist($project);
        $this->entityManager()->flush();
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(2);
        $this->entityManager()->persist($association);
        $this->entityManager()->flush();

        return [$team, $type, $project];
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
     * @param array<string, mixed>|null $description
     * @param array<string, mixed>|null $dod
     */
    private function persistTask(string $title, Developer $creator, ?array $description = null, ?array $dod = null): Task
    {
        $unique = $title.' '.bin2hex(random_bytes(4));
        $project = new Project('Project '.$unique);
        $team = new Team('Team '.$unique);
        $type = new TaskType('Type '.$unique);
        $task = new Task($title, $project, $team, $type, $this->managed($creator));
        $task->setDescription($description);
        $task->setDod($dod);
        $this->entityManager()->persist($project);
        $this->entityManager()->persist($team);
        $this->entityManager()->persist($type);
        $this->entityManager()->persist($task);
        $this->entityManager()->flush();

        return $task;
    }

    private function persistAttachment(Attachment $attachment): Attachment
    {
        $this->entityManager()->persist($attachment);
        $this->entityManager()->flush();

        return $attachment;
    }

    private function key(): string
    {
        return 'task-editing-'.bin2hex(random_bytes(12));
    }

    private function countTasks(Team $team): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM task WHERE team_id = ?', [$team->getId()]);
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

    private function managedTask(Task $task): Task
    {
        if ($this->entityManager()->contains($task)) {
            return $task;
        }
        $managed = $this->entityManager()->find(Task::class, $task->getId());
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
