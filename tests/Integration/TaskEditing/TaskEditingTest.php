<?php

namespace App\Tests\Integration\TaskEditing;

use App\Domain\RichText\Exception\InvalidRichTextException;
use App\Domain\Task\Exception\InvalidTaskTitleException;
use App\Entity\Attachment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Service\Task\TaskEditCommand;
use App\Service\Task\TaskEditing;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 027: the task editing use case (App\Service\Task\TaskEditing), title, description, DoD.
 *
 * Contract:
 * - App\Service\Task\TaskEditCommand: final readonly class, constructor (named arguments, all
 *   optional) (?string $title = null, ?array $description = null, bool $descriptionProvided = false,
 *   ?array $dod = null, bool $dodProvided = false).
 *   - $title null = unchanged;
 *   - $description / $dod are applied only when the matching *Provided flag is true; then null
 *     clears the field. Not provided = unchanged.
 *   TASK 028 adds (?float $storyPoints = null, bool $storyPointsProvided = false) the same way.
 * - TaskEditing::edit(Task $task, Developer $actor, TaskEditCommand $command): void -- validates
 *   everything first, then applies and flushes:
 *   - title trimmed, 1..255 characters, else App\Domain\Task\Exception\InvalidTaskTitleException;
 *   - description validated by App\Service\RichText\RichTextValidator with
 *     AttachmentContext::Description, DoD with AttachmentContext::Dod, else
 *     App\Domain\RichText\Exception\InvalidRichTextException;
 *   - documents stored exactly as given;
 *   - on any exception nothing is changed (neither the entity nor the database).
 *
 * Fetched with static::getContainer()->get(...): the service must stay available in the test
 * container (used by a controller, or a public `test.` alias).
 */
final class TaskEditingTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private TaskEditing $editing;
    private Developer $developer;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->editing = self::getContainer()->get(TaskEditing::class);
        $this->developer = $this->newDeveloper('editing-'.bin2hex(random_bytes(4)).'@example.com', 'Alice');
    }

    public function testAnEmptyCommandChangesNothing(): void
    {
        $task = $this->newTask('Fix login', self::doc('Old description'), self::doc('Old DoD'));

        $this->editing->edit($task, $this->developer, new TaskEditCommand());

        $this->assertStored($task, 'Fix login', self::doc('Old description'), self::doc('Old DoD'));
    }

    public function testEditsTheTitleOnly(): void
    {
        $task = $this->newTask('Fix login', self::doc('Old description'), self::doc('Old DoD'));

        $this->editing->edit($task, $this->developer, new TaskEditCommand(title: "  Fix the login page \n"));

        self::assertSame('Fix the login page', $task->getTitle());
        $this->assertStored($task, 'Fix the login page', self::doc('Old description'), self::doc('Old DoD'));
    }

    public function testEditsTheDescriptionOnly(): void
    {
        $task = $this->newTask('Fix login', self::doc('Old description'), self::doc('Old DoD'));
        $description = ['type' => 'doc', 'content' => [
            ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Context']]],
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'Users ', 'marks' => [['type' => 'bold'], ['type' => 'italic']]],
                ['type' => 'text', 'text' => 'cannot log in, see '],
                ['type' => 'text', 'text' => 'the logs', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://logs.example.com/x', 'target' => '_blank', 'rel' => 'noopener noreferrer nofollow', 'class' => null]]]],
            ]],
        ]];

        $this->editing->edit($task, $this->developer, new TaskEditCommand(description: $description, descriptionProvided: true));

        $this->assertStored($task, 'Fix login', $description, self::doc('Old DoD'));
    }

    public function testEditsTheDodOnly(): void
    {
        $task = $this->newTask('Fix login', self::doc('Old description'), null);
        $dod = ['type' => 'doc', 'content' => [
            ['type' => 'orderedList', 'attrs' => ['start' => 1], 'content' => [
                ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'php bin/phpunit passes', 'marks' => [['type' => 'code']]]]]]],
                ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Login works']]]]],
            ]],
        ]];

        $this->editing->edit($task, $this->developer, new TaskEditCommand(dod: $dod, dodProvided: true));

        $this->assertStored($task, 'Fix login', self::doc('Old description'), $dod);
    }

    public function testEditsEverythingAtOnce(): void
    {
        $task = $this->newTask('Fix login', null, null);

        $this->editing->edit($task, $this->developer, new TaskEditCommand(
            title: 'Fix the login page',
            description: self::doc('New description'),
            descriptionProvided: true,
            dod: self::doc('New DoD'),
            dodProvided: true,
        ));

        $this->assertStored($task, 'Fix the login page', self::doc('New description'), self::doc('New DoD'));
    }

    public function testNullClearsWhenProvided(): void
    {
        $task = $this->newTask('Fix login', self::doc('Old description'), self::doc('Old DoD'));

        $this->editing->edit($task, $this->developer, new TaskEditCommand(description: null, descriptionProvided: true));

        self::assertNull($task->getDescription());
        $task = $this->assertStored($task, 'Fix login', null, self::doc('Old DoD'));

        $this->editing->edit($task, $this->developer, new TaskEditCommand(dod: null, dodProvided: true));

        $this->assertStored($task, 'Fix login', null, null);
    }

    public function testAValueWithoutItsPresenceFlagIsIgnored(): void
    {
        $task = $this->newTask('Fix login', self::doc('Old description'), self::doc('Old DoD'));

        $this->editing->edit($task, $this->developer, new TaskEditCommand(description: self::doc('Ignored'), dod: self::doc('Ignored too')));

        $this->assertStored($task, 'Fix login', self::doc('Old description'), self::doc('Old DoD'));
    }

    public function testKeepsAnImageOfTheTaskDescription(): void
    {
        $task = $this->newTask('Fix login', null, null);
        $image = $this->persist(Attachment::forDescription($task, $this->developer, 'screen.png', 'image/png', 10, $this->key()));
        $description = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Screenshot:']]],
            ['type' => 'image', 'attrs' => ['attachmentId' => $image->getId(), 'alt' => 'Login error', 'title' => null]],
        ]];

        $this->editing->edit($task, $this->developer, new TaskEditCommand(description: $description, descriptionProvided: true));

        $this->assertStored($task, 'Fix login', $description, null);
    }

    public function testKeepsAnImageOfTheTaskDod(): void
    {
        $task = $this->newTask('Fix login', null, null);
        $image = $this->persist(Attachment::forDod($task, $this->developer, 'expected.png', 'image/png', 10, $this->key()));
        $dod = ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['attachmentId' => $image->getId()]]]];

        $this->editing->edit($task, $this->developer, new TaskEditCommand(dod: $dod, dodProvided: true));

        $this->assertStored($task, 'Fix login', null, $dod);
    }

    // ---------------------------------------------------------------- refusals

    public function testABlankTitleChangesNothing(): void
    {
        $task = $this->newTask('Fix login', self::doc('Old description'), null);

        try {
            $this->editing->edit($task, $this->developer, new TaskEditCommand(title: "  \n ", description: self::doc('New description'), descriptionProvided: true));
            self::fail('InvalidTaskTitleException expected.');
        } catch (InvalidTaskTitleException) {
        }

        self::assertSame('Fix login', $task->getTitle());
        self::assertSame(self::doc('Old description'), $task->getDescription());
        $this->assertStored($task, 'Fix login', self::doc('Old description'), null);
    }

    public function testATooLongTitleIsRefused(): void
    {
        $task = $this->newTask('Fix login', null, null);

        $this->expectException(InvalidTaskTitleException::class);

        $this->editing->edit($task, $this->developer, new TaskEditCommand(title: str_repeat('a', 256)));
    }

    public function testAnInvalidDescriptionChangesNothing(): void
    {
        $task = $this->newTask('Fix login', self::doc('Old description'), self::doc('Old DoD'));
        $invalid = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'click', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]]],
        ]]]];

        try {
            $this->editing->edit($task, $this->developer, new TaskEditCommand(
                title: 'New title',
                description: $invalid,
                descriptionProvided: true,
                dod: self::doc('New DoD'),
                dodProvided: true,
            ));
            self::fail('InvalidRichTextException expected.');
        } catch (InvalidRichTextException) {
        }

        self::assertSame('Fix login', $task->getTitle());
        self::assertSame(self::doc('Old description'), $task->getDescription());
        self::assertSame(self::doc('Old DoD'), $task->getDod());
        $this->assertStored($task, 'Fix login', self::doc('Old description'), self::doc('Old DoD'));
    }

    public function testAnInvalidDodChangesNothing(): void
    {
        $task = $this->newTask('Fix login', self::doc('Old description'), self::doc('Old DoD'));
        $invalid = ['type' => 'doc', 'content' => [['type' => 'iframe', 'attrs' => ['src' => 'https://evil.example']]]];

        try {
            $this->editing->edit($task, $this->developer, new TaskEditCommand(
                title: 'New title',
                description: self::doc('New description'),
                descriptionProvided: true,
                dod: $invalid,
                dodProvided: true,
            ));
            self::fail('InvalidRichTextException expected.');
        } catch (InvalidRichTextException) {
        }

        self::assertSame('Fix login', $task->getTitle());
        self::assertSame(self::doc('Old description'), $task->getDescription());
        self::assertSame(self::doc('Old DoD'), $task->getDod());
        $this->assertStored($task, 'Fix login', self::doc('Old description'), self::doc('Old DoD'));
    }

    public function testRefusesAnImageOfAnotherTask(): void
    {
        $task = $this->newTask('Fix login', null, null);
        $otherTask = $this->newTask('Other task', null, null);
        $image = $this->persist(Attachment::forDescription($otherTask, $this->developer, 'screen.png', 'image/png', 10, $this->key()));

        try {
            $this->editing->edit($task, $this->developer, new TaskEditCommand(
                description: ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['attachmentId' => $image->getId()]]]],
                descriptionProvided: true,
            ));
            self::fail('InvalidRichTextException expected.');
        } catch (InvalidRichTextException) {
        }

        $this->assertStored($task, 'Fix login', null, null);
    }

    public function testRefusesADescriptionImageInTheDod(): void
    {
        $task = $this->newTask('Fix login', null, null);
        $image = $this->persist(Attachment::forDescription($task, $this->developer, 'screen.png', 'image/png', 10, $this->key()));

        try {
            $this->editing->edit($task, $this->developer, new TaskEditCommand(
                dod: ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['attachmentId' => $image->getId()]]]],
                dodProvided: true,
            ));
            self::fail('InvalidRichTextException expected.');
        } catch (InvalidRichTextException) {
        }

        $this->assertStored($task, 'Fix login', null, null);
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
     * Checks the database row and the entity reloaded from a cleared EntityManager; returns
     * the reloaded (managed) task.
     *
     * @param array<string, mixed>|null $description
     * @param array<string, mixed>|null $dod
     */
    private function assertStored(Task $task, string $title, ?array $description, ?array $dod): Task
    {
        $row = $this->connection->fetchAssociative('SELECT title, description, dod FROM task WHERE id = ?', [$task->getId()]);
        self::assertIsArray($row);
        self::assertSame($title, $row['title']);
        self::assertSame($description, null === $row['description'] ? null : json_decode((string) $row['description'], true, flags: \JSON_THROW_ON_ERROR));
        self::assertSame($dod, null === $row['dod'] ? null : json_decode((string) $row['dod'], true, flags: \JSON_THROW_ON_ERROR));

        $id = $task->getId();
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Task::class, $id);
        self::assertNotNull($reloaded);
        self::assertSame($title, $reloaded->getTitle());
        self::assertSame($description, $reloaded->getDescription());
        self::assertSame($dod, $reloaded->getDod());
        // Later edits in the same test work on the reloaded entities.
        $this->developer = $this->reload($this->developer);

        return $reloaded;
    }

    private function reload(Developer $developer): Developer
    {
        $managed = $this->entityManager->find(Developer::class, $developer->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    /**
     * @param array<string, mixed>|null $description
     * @param array<string, mixed>|null $dod
     */
    private function newTask(string $title, ?array $description, ?array $dod): Task
    {
        $unique = $title.' '.bin2hex(random_bytes(4));
        $project = new Project('Project '.$unique);
        $team = new Team('Team '.$unique);
        $type = new TaskType('Type '.$unique);
        $this->entityManager->persist($project);
        $this->entityManager->persist($team);
        $this->entityManager->persist($type);
        $task = new Task($title, $project, $team, $type, $this->developer);
        $task->setDescription($description);
        $task->setDod($dod);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return $task;
    }

    private function newDeveloper(string $email, string $name): Developer
    {
        $developer = new Developer($email, $name);
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    private function persist(Attachment $attachment): Attachment
    {
        $this->entityManager->persist($attachment);
        $this->entityManager->flush();

        return $attachment;
    }

    private function key(): string
    {
        return 'editing-'.bin2hex(random_bytes(12));
    }
}
