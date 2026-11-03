<?php

namespace App\Tests\Integration\RichText;

use App\Domain\RichText\Exception\InvalidRichTextException;
use App\Entity\Attachment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Task\TaskCreation;
use App\Service\Task\TaskCreationCommand;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 027: TaskCreation::create() validates the description and the DoD with
 * App\Service\RichText\RichTextValidator (same rules as editing) and throws
 * App\Domain\RichText\Exception\InvalidRichTextException, nothing created.
 * A new task has no attachment yet: any image / attachment node is refused.
 */
final class TaskCreationRichTextTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private TaskCreation $creation;
    private Developer $developer;
    private Team $team;
    private TaskType $type;
    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->creation = self::getContainer()->get(TaskCreation::class);

        $suffix = bin2hex(random_bytes(4));
        $this->developer = new Developer('creation-richtext-'.$suffix.'@example.com', 'Alice');
        $this->developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->team = new Team('Core '.$suffix);
        $this->type = new TaskType('Feature '.$suffix);
        $this->project = new Project('Website '.$suffix);
        $this->entityManager->persist($this->developer);
        $this->entityManager->persist($this->team);
        $this->entityManager->persist($this->type);
        $this->entityManager->persist($this->project);
        $this->entityManager->flush();
        $association = new TeamTaskType($this->team, $this->type);
        $association->changeRequiredApprovals(2);
        $this->entityManager->persist($association);
        $this->entityManager->flush();
    }

    public function testValidRichTextIsStoredAsGiven(): void
    {
        $description = ['type' => 'doc', 'content' => [
            ['type' => 'heading', 'attrs' => ['level' => 3], 'content' => [['type' => 'text', 'text' => 'Context']]],
            ['type' => 'blockquote', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'It fails', 'marks' => [['type' => 'strike']]]]]]],
        ]];
        $dod = ['type' => 'doc', 'content' => [['type' => 'codeBlock', 'attrs' => ['language' => null], 'content' => [['type' => 'text', 'text' => 'php bin/phpunit']]]]];

        $task = $this->creation->create($this->developer, $this->command(description: $description, dod: $dod));

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Task::class, $task->getId());
        self::assertNotNull($reloaded);
        self::assertSame($description, $reloaded->getDescription());
        self::assertSame($dod, $reloaded->getDod());
    }

    public function testAnInvalidDescriptionCreatesNothing(): void
    {
        $this->assertRefused($this->command(description: ['type' => 'doc', 'content' => [['type' => 'script', 'text' => 'alert(1)']]]));
    }

    public function testAnInvalidDodCreatesNothing(): void
    {
        $this->assertRefused($this->command(dod: ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'click', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]]],
        ]]]]));
    }

    public function testAnImageCannotBeReferencedAtCreation(): void
    {
        $existing = new Task('Existing', $this->project, $this->team, $this->type, $this->developer);
        $this->entityManager->persist($existing);
        $this->entityManager->flush();
        $image = Attachment::forDescription($existing, $this->developer, 'screen.png', 'image/png', 10, 'creation-richtext-'.bin2hex(random_bytes(12)));
        $this->entityManager->persist($image);
        $this->entityManager->flush();

        $this->assertRefused($this->command(description: ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['attachmentId' => $image->getId()]]]]), alreadyInTeam: 1);
    }

    public function testAnAttachmentNodeCannotBeReferencedAtCreation(): void
    {
        $this->assertRefused($this->command(dod: ['type' => 'doc', 'content' => [['type' => 'attachment', 'attrs' => ['attachmentId' => 1, 'name' => 'logs.zip']]]]));
    }

    /**
     * @param array<string, mixed>|null $description
     * @param array<string, mixed>|null $dod
     */
    private function command(?array $description = null, ?array $dod = null): TaskCreationCommand
    {
        return new TaskCreationCommand(
            title: 'Fix login',
            teamId: (int) $this->team->getId(),
            typeId: (int) $this->type->getId(),
            projectId: $this->project->getId(),
            description: $description,
            dod: $dod,
        );
    }

    private function assertRefused(TaskCreationCommand $command, int $alreadyInTeam = 0): void
    {
        try {
            $this->creation->create($this->developer, $command);
            self::fail('InvalidRichTextException expected.');
        } catch (InvalidRichTextException) {
        }

        self::assertSame($alreadyInTeam, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM task WHERE team_id = ?', [$this->team->getId()]));
    }
}
