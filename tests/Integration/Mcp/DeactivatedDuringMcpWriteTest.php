<?php

namespace App\Tests\Integration\Mcp;

use App\Domain\Developer\Exception\InactiveDeveloperException;
use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Comment\McpCommentAddition;
use App\Service\Task\McpTaskCreation;
use App\Service\Task\McpTaskFinish;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 200 (point 2, TASK 059 / 060 "deactivation immediately invalidates MCP access"): a developer
 * deactivated between the authentication of the MCP request and the write is refused by the
 * write itself, like TaskAssignments::assignSelf() for start_task.
 *
 * The authenticated Developer is the one loaded by the authenticator: still active in memory.
 * The deactivation is committed behind its back (plain SQL, as a concurrent request would), so
 * the in-memory entity is stale. create_task, add_comment and finish_task must then throw
 * InactiveDeveloperException and change nothing.
 */
final class DeactivatedDuringMcpWriteTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private string $suffix;
    private Team $team;
    private TaskType $type;
    private Project $project;
    private Developer $creator;
    private Developer $agent;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->suffix = bin2hex(random_bytes(4));

        $this->creator = $this->developer('creator');
        $this->agent = $this->developer('agent');
        $this->team = new Team('Deactivated MCP '.$this->suffix);
        $this->team->addMember($this->creator);
        $this->team->addMember($this->agent);
        $this->type = new TaskType('Deactivated MCP type '.$this->suffix);
        $this->project = new Project('Deactivated MCP project '.$this->suffix);
        $association = new TeamTaskType($this->team, $this->type);
        $association->changeStoryPointsRequired(false);
        foreach ([$this->team, $this->type, $this->project, $association] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
    }

    public function testCreateTaskIsRefusedToADeveloperDeactivatedSinceAuthentication(): void
    {
        $title = 'Created after deactivation '.$this->suffix;
        $this->deactivateBehindTheBack($this->agent);

        try {
            self::getContainer()->get(McpTaskCreation::class)->create(
                $this->agent,
                $title,
                (int) $this->team->getId(),
                (int) $this->type->getId(),
                (int) $this->project->getId(),
                self::document('Done when it works'),
            );
            self::fail('InactiveDeveloperException expected.');
        } catch (InactiveDeveloperException) {
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM task WHERE title = ?', [$title]));
    }

    public function testAddCommentIsRefusedToADeveloperDeactivatedSinceAuthentication(): void
    {
        $task = $this->task(TaskStatus::ToDo);
        $this->deactivateBehindTheBack($this->agent);

        try {
            self::getContainer()->get(McpCommentAddition::class)->add((int) $task->getId(), $this->agent, self::document('Too late'));
            self::fail('InactiveDeveloperException expected.');
        } catch (InactiveDeveloperException) {
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM comment WHERE task_id = ?', [$task->getId()]));
    }

    public function testFinishTaskIsRefusedToADeveloperDeactivatedSinceAuthentication(): void
    {
        $task = $this->task(TaskStatus::InProgress, assignee: $this->agent);
        $this->deactivateBehindTheBack($this->agent);

        try {
            self::getContainer()->get(McpTaskFinish::class)->finish((int) $task->getId(), $this->agent);
            self::fail('InactiveDeveloperException expected.');
        } catch (InactiveDeveloperException) {
        }

        self::assertSame('in_progress', $this->connection->fetchOne('SELECT status FROM task WHERE id = ?', [$task->getId()]));
    }

    public function testAnActiveDeveloperStillWrites(): void
    {
        $task = $this->task(TaskStatus::InProgress, assignee: $this->agent);

        self::assertNotNull(self::getContainer()->get(McpCommentAddition::class)->add((int) $task->getId(), $this->agent, self::document('Still here')));
        self::assertNotNull(self::getContainer()->get(McpTaskFinish::class)->finish((int) $task->getId(), $this->agent));
        self::assertSame('done', $this->connection->fetchOne('SELECT status FROM task WHERE id = ?', [$task->getId()]));
    }

    // ---------------------------------------------------------------- helpers

    private function developer(string $name): Developer
    {
        $developer = new Developer($name.'.'.$this->suffix.'@example.com', ucfirst($name));
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    /** Commits the deactivation without touching the loaded entity, which stays active in memory. */
    private function deactivateBehindTheBack(Developer $developer): void
    {
        $this->connection->executeStatement('UPDATE developer SET active = false WHERE id = ?', [$developer->getId()]);
        self::assertTrue($developer->isActive(), 'The authenticated entity must stay stale for the test to be meaningful.');
    }

    /** A task planned in a new active sprint of the team, with the given status and assignee. */
    private function task(TaskStatus $status, ?Developer $assignee = null): Task
    {
        $task = new Task('Deactivated MCP task '.$this->suffix, $this->project, $this->team, $this->type, $this->creator);
        $task->moveToStatus($status);
        if (null !== $assignee) {
            $task->assign($assignee);
        }
        $sprint = new Sprint($this->team, 1, 'Sprint '.$this->suffix);
        $this->entityManager->persist($task);
        $this->entityManager->persist($sprint);
        $this->entityManager->flush();
        $this->entityManager->persist(SprintOccurrence::planned($sprint, $task, null));
        $this->entityManager->flush();

        return $task;
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    }
}
