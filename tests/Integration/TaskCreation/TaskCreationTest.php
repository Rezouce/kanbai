<?php

namespace App\Tests\Integration\TaskCreation;

use App\Domain\Task\Exception\InvalidStoryPointsException;
use App\Domain\Task\Exception\InvalidTaskProjectException;
use App\Domain\Task\Exception\InvalidTaskTeamException;
use App\Domain\Task\Exception\InvalidTaskTitleException;
use App\Domain\Task\Exception\InvalidTaskTypeException;
use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Task\ReadyForWork;
use App\Service\Task\TaskCreation;
use App\Service\Task\TaskCreationCommand;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 026: the task creation use case (App\Service\Task\TaskCreation).
 *
 * Contract:
 * - App\Service\Task\TaskCreationCommand: final readonly class, constructor (named arguments)
 *   (string $title, int $teamId, int $typeId, ?int $projectId = null, ?string $projectName = null,
 *    ?array $description = null, ?array $dod = null, ?float $storyPoints = null).
 * - TaskCreation::create(Developer $creator, TaskCreationCommand $command): Task -- creates,
 *   flushes and returns the task:
 *   - title trimmed; status To do; creator = $creator; no assignees; description / dod /
 *     story points as given;
 *   - project: $projectId (existing, active) or $projectName (trimmed; an active project with that
 *     name, case-insensitive, is reused; otherwise a new project is created in the same
 *     transaction as the task);
 *   - backlog ordered by backlogPosition ASC: position = (minimum position of the team's
 *     non-archived tasks) - 1, or 0 when there is none.
 *   Throws (all \DomainException subclasses in App\Domain\Task\Exception, nothing created):
 *   - InvalidTaskTitleException: blank (after trim) or longer than 255 characters;
 *   - InvalidTaskProjectException: none or both of projectId / projectName, blank projectName,
 *     unknown or archived projectId, projectName matching an archived project;
 *   - InvalidTaskTeamException: unknown or archived team;
 *   - InvalidTaskTypeException: unknown or soft-deleted type, or type not associated with the team;
 *   - InvalidStoryPointsException: negative story points.
 * - The approval rules of the (team, type) association apply immediately (ReadyForWork).
 *
 * Fetched with static::getContainer()->get(...): the services must stay available in the test
 * container (used by a controller, or a public `test.` alias).
 */
final class TaskCreationTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private TaskCreation $creation;
    private string $suffix;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->creation = self::getContainer()->get(TaskCreation::class);
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testCreatesATaskWithAllFields(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');
        $description = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Users cannot log in.']]]]];
        $dod = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Tests pass.']]]]];

        $task = $this->creation->create($alice, new TaskCreationCommand(
            title: '  Fix login  ',
            teamId: (int) $team->getId(),
            typeId: (int) $type->getId(),
            projectId: $project->getId(),
            description: $description,
            dod: $dod,
            storyPoints: 2.5,
        ));

        self::assertNotNull($task->getId());
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Task::class, $task->getId());
        self::assertNotNull($reloaded);
        self::assertSame('Fix login', $reloaded->getTitle());
        self::assertSame($project->getId(), $reloaded->getProject()->getId());
        self::assertSame($team->getId(), $reloaded->getTeam()->getId());
        self::assertSame($type->getId(), $reloaded->getType()->getId());
        self::assertSame($alice->getId(), $reloaded->getCreator()->getId());
        self::assertSame(TaskStatus::ToDo, $reloaded->getStatus());
        self::assertSame([], $reloaded->getAssignees());
        self::assertSame($description, $reloaded->getDescription());
        self::assertSame($dod, $reloaded->getDod());
        self::assertSame(2.5, $reloaded->getStoryPoints());
        self::assertSame(0, $reloaded->getBacklogPosition());
        self::assertFalse($reloaded->isBlocked());
        self::assertFalse($reloaded->isArchived());
        self::assertSame(0, $reloaded->countApprovals());
    }

    public function testOptionalFieldsDefaultToEmpty(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');

        $task = $this->creation->create($alice, $this->command($team, $type, projectId: $project->getId()));

        $row = $this->connection->fetchAssociative('SELECT description, dod, story_points FROM task WHERE id = ?', [$task->getId()]);
        self::assertSame(['description' => null, 'dod' => null, 'story_points' => null], $row);
    }

    public function testZeroStoryPointsAreAllowed(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');

        $task = $this->creation->create($alice, $this->command($team, $type, projectId: $project->getId(), storyPoints: 0.0));

        $stored = $this->connection->fetchOne('SELECT story_points FROM task WHERE id = ?', [$task->getId()]);
        self::assertNotNull($stored);
        self::assertSame(0.0, (float) $stored);
    }

    // ---------------------------------------------------------------- project

    public function testAProjectNameMatchingAnActiveProjectReusesIt(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');
        $projectsBefore = $this->countProjects();

        $task = $this->creation->create($alice, $this->command($team, $type, projectName: ' '.mb_strtoupper($project->getName()).'  '));

        self::assertSame($project->getId(), $task->getProject()->getId());
        self::assertSame($projectsBefore, $this->countProjects());
    }

    public function testANewProjectNameCreatesAnActiveProject(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $name = 'Mobile app '.$this->suffix;

        $task = $this->creation->create($alice, $this->command($team, $type, projectName: '  '.$name.' '));

        $row = $this->connection->fetchAssociative('SELECT id, name, archived FROM project WHERE LOWER(name) = LOWER(?)', [$name]);
        self::assertIsArray($row);
        self::assertSame($name, $row['name']);
        self::assertFalse((bool) $row['archived']);
        self::assertSame((int) $row['id'], $task->getProject()->getId());
    }

    public function testAProjectNameMatchingAnArchivedProjectIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Legacy site', archived: true);
        $projectsBefore = $this->countProjects();

        try {
            $this->creation->create($alice, $this->command($team, $type, projectName: mb_strtolower($project->getName())));
            self::fail('An archived project must be refused.');
        } catch (InvalidTaskProjectException $exception) {
            self::assertInstanceOf(\DomainException::class, $exception);
        }

        self::assertSame(0, $this->countTasks($team));
        self::assertSame($projectsBefore, $this->countProjects());
    }

    public function testAnArchivedProjectIdIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Legacy site', archived: true);

        $this->expectException(InvalidTaskProjectException::class);

        try {
            $this->creation->create($alice, $this->command($team, $type, projectId: $project->getId()));
        } finally {
            self::assertSame(0, $this->countTasks($team));
        }
    }

    public function testAnUnknownProjectIdIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);

        $this->expectException(InvalidTaskProjectException::class);

        try {
            $this->creation->create($alice, $this->command($team, $type, projectId: 999999999));
        } finally {
            self::assertSame(0, $this->countTasks($team));
        }
    }

    public function testNoProjectIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);

        $this->expectException(InvalidTaskProjectException::class);

        try {
            $this->creation->create($alice, $this->command($team, $type));
        } finally {
            self::assertSame(0, $this->countTasks($team));
        }
    }

    public function testABlankProjectNameIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $projectsBefore = $this->countProjects();

        try {
            $this->creation->create($alice, $this->command($team, $type, projectName: '   '));
            self::fail('A blank project name must be refused.');
        } catch (InvalidTaskProjectException) {
        }

        self::assertSame(0, $this->countTasks($team));
        self::assertSame($projectsBefore, $this->countProjects());
    }

    public function testBothProjectIdAndNameAreRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');
        $projectsBefore = $this->countProjects();

        try {
            $this->creation->create($alice, $this->command($team, $type, projectId: $project->getId(), projectName: 'Mobile app '.$this->suffix));
            self::fail('Both a project id and a project name must be refused.');
        } catch (InvalidTaskProjectException) {
        }

        self::assertSame(0, $this->countTasks($team));
        self::assertSame($projectsBefore, $this->countProjects());
    }

    public function testARefusedCreationDoesNotCreateTheNewProject(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($platform, $type, 2);
        $name = 'Mobile app '.$this->suffix;

        try {
            $this->creation->create($alice, $this->command($core, $type, projectName: $name));
            self::fail('A type not associated with the team must be refused.');
        } catch (InvalidTaskTypeException) {
        }

        self::assertSame(0, $this->countTasks($core));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM project WHERE LOWER(name) = LOWER(?)', [$name]));
    }

    // ---------------------------------------------------------------- title, team, type, story points

    public function testABlankTitleIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');

        $this->expectException(InvalidTaskTitleException::class);

        try {
            $this->creation->create($alice, $this->command($team, $type, title: "  \t ", projectId: $project->getId()));
        } finally {
            self::assertSame(0, $this->countTasks($team));
        }
    }

    public function testATooLongTitleIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');

        $this->expectException(InvalidTaskTitleException::class);

        try {
            $this->creation->create($alice, $this->command($team, $type, title: str_repeat('a', 256), projectId: $project->getId()));
        } finally {
            self::assertSame(0, $this->countTasks($team));
        }
    }

    public function testATitleOf255CharactersIsAccepted(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');

        $task = $this->creation->create($alice, $this->command($team, $type, title: str_repeat('a', 255), projectId: $project->getId()));

        self::assertSame(str_repeat('a', 255), $task->getTitle());
    }

    public function testAnArchivedTeamIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistArchivedTeam('Legacy');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');

        $this->expectException(InvalidTaskTeamException::class);

        try {
            $this->creation->create($alice, $this->command($team, $type, projectId: $project->getId()));
        } finally {
            self::assertSame(0, $this->countTasks($team));
        }
    }

    public function testAnUnknownTeamIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $type = $this->persistType('Feature');
        $project = $this->persistProject('Website');

        $this->expectException(InvalidTaskTeamException::class);

        try {
            $this->creation->create($alice, new TaskCreationCommand(title: 'Fix login', teamId: 999999999, typeId: (int) $type->getId(), projectId: $project->getId()));
        } finally {
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM task WHERE project_id = ?', [$project->getId()]));
        }
    }

    public function testATypeNotAssociatedWithTheTeamIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($platform, $type, 2);
        $project = $this->persistProject('Website');

        $this->expectException(InvalidTaskTypeException::class);

        try {
            $this->creation->create($alice, $this->command($core, $type, projectId: $project->getId()));
        } finally {
            self::assertSame(0, $this->countTasks($core));
        }
    }

    public function testADeletedTypeIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $type->markAsDeleted();
        $this->entityManager->flush();
        $project = $this->persistProject('Website');

        $this->expectException(InvalidTaskTypeException::class);

        try {
            $this->creation->create($alice, $this->command($team, $type, projectId: $project->getId()));
        } finally {
            self::assertSame(0, $this->countTasks($team));
        }
    }

    public function testAnUnknownTypeIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $project = $this->persistProject('Website');

        $this->expectException(InvalidTaskTypeException::class);

        try {
            $this->creation->create($alice, new TaskCreationCommand(title: 'Fix login', teamId: (int) $team->getId(), typeId: 999999999, projectId: $project->getId()));
        } finally {
            self::assertSame(0, $this->countTasks($team));
        }
    }

    public function testNegativeStoryPointsAreRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');

        $this->expectException(InvalidStoryPointsException::class);

        try {
            $this->creation->create($alice, $this->command($team, $type, projectId: $project->getId(), storyPoints: -0.5));
        } finally {
            self::assertSame(0, $this->countTasks($team));
        }
    }

    // ---------------------------------------------------------------- backlog and rules

    public function testNewTasksAreFirstInTheBacklogOfTheirTeam(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Feature');
        $this->persistAssociation($core, $type, 2);
        $this->persistAssociation($platform, $type, 2);
        $project = $this->persistProject('Website');
        $otherTeamTask = $this->persistTask($platform, $type, $alice, position: -50);

        $first = $this->creation->create($alice, $this->command($core, $type, title: 'First', projectId: $project->getId()));
        $second = $this->creation->create($alice, $this->command($core, $type, title: 'Second', projectId: $project->getId()));
        $third = $this->creation->create($alice, $this->command($core, $type, title: 'Third', projectId: $project->getId()));

        self::assertSame(0, $first->getBacklogPosition());
        self::assertSame(-1, $second->getBacklogPosition());
        self::assertSame(-2, $third->getBacklogPosition());
        self::assertSame(-50, (int) $this->connection->fetchOne('SELECT backlog_position FROM task WHERE id = ?', [$otherTeamTask->getId()]));

        $platformTask = $this->creation->create($alice, $this->command($platform, $type, title: 'Platform', projectId: $project->getId()));
        self::assertSame(-51, $platformTask->getBacklogPosition());
        self::assertSame(-2, (int) $this->connection->fetchOne('SELECT backlog_position FROM task WHERE id = ?', [$third->getId()]));
    }

    public function testArchivedTasksAreIgnoredForTheNewPosition(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, 2);
        $project = $this->persistProject('Website');
        $this->persistTask($team, $type, $alice, position: 4);
        $this->persistTask($team, $type, $alice, position: -30, archived: true);

        $task = $this->creation->create($alice, $this->command($team, $type, projectId: $project->getId()));

        self::assertSame(3, $task->getBacklogPosition());
    }

    public function testApprovalRulesApplyImmediately(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $noApproval = $this->persistType('Chore');
        $twoApprovals = $this->persistType('Feature');
        $this->persistAssociation($team, $noApproval, 0);
        $this->persistAssociation($team, $twoApprovals, 2);
        $project = $this->persistProject('Website');
        /** @var ReadyForWork $readyForWork */
        $readyForWork = self::getContainer()->get(ReadyForWork::class);

        $ready = $this->creation->create($alice, $this->command($team, $noApproval, projectId: $project->getId()));
        $notReady = $this->creation->create($alice, $this->command($team, $twoApprovals, projectId: $project->getId()));

        self::assertTrue($readyForWork->isReady($ready));
        self::assertFalse($readyForWork->isReady($notReady));
    }

    // ---------------------------------------------------------------- helpers

    private function command(Team $team, TaskType $type, string $title = 'Fix login', ?int $projectId = null, ?string $projectName = null, ?float $storyPoints = null): TaskCreationCommand
    {
        return new TaskCreationCommand(
            title: $title,
            teamId: (int) $team->getId(),
            typeId: (int) $type->getId(),
            projectId: $projectId,
            projectName: $projectName,
            storyPoints: $storyPoints,
        );
    }

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = self::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, 'S3cret-password!');
    }

    private function persistTeam(string $name): Team
    {
        $team = new Team($name);
        $this->entityManager->persist($team);
        $this->entityManager->flush();

        return $team;
    }

    private function persistArchivedTeam(string $name): Team
    {
        $team = $this->persistTeam($name);
        $sprint = new Sprint($team, 1, 'Sprint 1 - '.$name.' '.$this->suffix);
        $this->entityManager->persist($sprint);
        $this->entityManager->flush();
        $sprint->close();
        $team->archive();
        $this->entityManager->flush();

        return $team;
    }

    /** Project names get a random suffix: they are unique (case-insensitively). */
    private function persistProject(string $name, bool $archived = false): Project
    {
        $project = new Project($name.' '.$this->suffix);
        if ($archived) {
            $project->archive();
        }
        $this->entityManager->persist($project);
        $this->entityManager->flush();

        return $project;
    }

    private function persistType(string $name): TaskType
    {
        $type = new TaskType($name.' '.$this->suffix);
        $this->entityManager->persist($type);
        $this->entityManager->flush();

        return $type;
    }

    private function persistAssociation(Team $team, TaskType $type, int $requiredApprovals): void
    {
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $this->entityManager->persist($association);
        $this->entityManager->flush();
    }

    private function persistTask(Team $team, TaskType $type, Developer $creator, int $position, bool $archived = false): Task
    {
        $project = new Project('Project '.bin2hex(random_bytes(6)));
        $task = new Task('Existing', $project, $team, $type, $creator);
        $task->setBacklogPosition($position);
        if ($archived) {
            $task->archive();
        }
        $this->entityManager->persist($project);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return $task;
    }

    private function countTasks(Team $team): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM task WHERE team_id = ?', [$team->getId()]);
    }

    private function countProjects(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM project');
    }
}
