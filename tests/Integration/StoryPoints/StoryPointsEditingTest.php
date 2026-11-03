<?php

namespace App\Tests\Integration\StoryPoints;

use App\Domain\Task\Exception\InvalidStoryPointsException;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Task\TaskCreation;
use App\Service\Task\TaskCreationCommand;
use App\Service\Task\TaskEditCommand;
use App\Service\Task\TaskEditing;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 028: story points through the creation and editing use cases.
 *
 * Contract:
 * - App\Service\Task\TaskEditing::edit(Task $task, Developer $actor, TaskEditCommand $command): void
 *   (TASK 027) applies the fields present in the command and flushes.
 * - App\Service\Task\TaskEditCommand (TASK 027, carries presence flags) gets the named constructor
 *   `public static function storyPoints(?float $storyPoints): self`: a command changing only the
 *   story points (present = true, even when null: null clears them); every other field absent.
 * - Value rules (App\Domain\Task\StoryPoints::assertValid()): null, 0 and any finite decimal >= 0,
 *   kept exactly as given (no rounding, no increment); negative, NAN, INF refused with
 *   App\Domain\Task\Exception\InvalidStoryPointsException, nothing changed (in memory nor in the
 *   database).
 * - Empty story points are allowed at creation and editing even when the (team, type) association
 *   requires them (TeamTaskType::areStoryPointsRequired()): that rule is checked only when the task
 *   enters a sprint (TASK 049/051).
 */
final class StoryPointsEditingTest extends KernelTestCase
{
    private const string PASSWORD = 'S3cret-password!';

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

    /**
     * @return iterable<string, array{float}>
     */
    public static function validValues(): iterable
    {
        yield 'zero' => [0.0];
        yield 'integer' => [5.0];
        yield 'quarter' => [0.25];
        yield 'two and a half' => [2.5];
        yield 'three decimals' => [1.333];
        yield 'one third' => [1 / 3];
        yield 'not a multiple of 0.5' => [0.7];
        yield 'many digits' => [1234.5678901234];
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function invalidValues(): iterable
    {
        yield 'negative integer' => [-1.0];
        yield 'negative decimal' => [-0.25];
        yield 'NaN' => [\NAN];
        yield 'infinity' => [\INF];
        yield 'negative infinity' => [-\INF];
    }

    // ---------------------------------------------------------------- editing

    #[DataProvider('validValues')]
    public function testEditingStoresTheValueExactly(float $storyPoints): void
    {
        [$alice, $task] = $this->taskWithStoryPoints(8.0);

        $this->editing()->edit($task, $alice, TaskEditCommand::storyPoints($storyPoints));

        self::assertSame($storyPoints, $task->getStoryPoints());
        self::assertSame($storyPoints, $this->reloaded($task)->getStoryPoints());
        self::assertSame($storyPoints, (float) $this->connection->fetchOne('SELECT story_points FROM task WHERE id = ?', [$task->getId()]));
    }

    public function testEditingWithNullClearsTheStoryPoints(): void
    {
        [$alice, $task] = $this->taskWithStoryPoints(3.5);

        $this->editing()->edit($task, $alice, TaskEditCommand::storyPoints(null));

        self::assertNull($this->reloaded($task)->getStoryPoints());
        self::assertNull($this->connection->fetchOne('SELECT story_points FROM task WHERE id = ?', [$task->getId()]));
    }

    public function testEditingOnlyTheStoryPointsKeepsTheOtherFields(): void
    {
        [$alice, $task] = $this->taskWithStoryPoints(1.0);
        $description = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Keep me.']]]]];
        $task->setDescription($description);
        $task->setDod($description);
        $this->entityManager->flush();

        $this->editing()->edit($task, $alice, TaskEditCommand::storyPoints(2.0));

        $reloaded = $this->reloaded($task);
        self::assertSame(2.0, $reloaded->getStoryPoints());
        self::assertSame('Estimate me', $reloaded->getTitle());
        self::assertSame($description, $reloaded->getDescription());
        self::assertSame($description, $reloaded->getDod());
    }

    #[DataProvider('invalidValues')]
    public function testEditingRefusesAnInvalidValueAndChangesNothing(float $storyPoints): void
    {
        [$alice, $task] = $this->taskWithStoryPoints(3.5);

        try {
            $this->editing()->edit($task, $alice, TaskEditCommand::storyPoints($storyPoints));
            self::fail('InvalidStoryPointsException expected.');
        } catch (InvalidStoryPointsException) {
        }

        self::assertSame(3.5, $task->getStoryPoints());
        self::assertSame(3.5, (float) $this->connection->fetchOne('SELECT story_points FROM task WHERE id = ?', [$task->getId()]));
    }

    public function testStoryPointsCanBeLeftEmptyWhenTheTeamRulesRequireThem(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, storyPointsRequired: true);
        $project = $this->persistProject('Website');

        $task = $this->creation->create($alice, new TaskCreationCommand(
            title: 'Estimate later',
            teamId: (int) $team->getId(),
            typeId: (int) $type->getId(),
            projectId: $project->getId(),
        ));
        self::assertNull($this->reloaded($task)->getStoryPoints());

        $task = $this->reloaded($task);
        $this->editing()->edit($task, $this->managed($alice), TaskEditCommand::storyPoints(3.0));
        self::assertSame(3.0, $this->reloaded($task)->getStoryPoints());

        $task = $this->reloaded($task);
        $this->editing()->edit($task, $this->managed($alice), TaskEditCommand::storyPoints(null));
        self::assertNull($this->reloaded($task)->getStoryPoints());
    }

    // ---------------------------------------------------------------- creation (complements TASK 026)

    #[DataProvider('validValues')]
    public function testCreationStoresTheValueExactly(float $storyPoints): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, storyPointsRequired: true);
        $project = $this->persistProject('Website');

        $task = $this->creation->create($alice, new TaskCreationCommand(
            title: 'Estimated',
            teamId: (int) $team->getId(),
            typeId: (int) $type->getId(),
            projectId: $project->getId(),
            storyPoints: $storyPoints,
        ));

        self::assertSame($storyPoints, $this->reloaded($task)->getStoryPoints());
        self::assertSame($storyPoints, (float) $this->connection->fetchOne('SELECT story_points FROM task WHERE id = ?', [$task->getId()]));
    }

    #[DataProvider('invalidValues')]
    public function testCreationRefusesAnInvalidValueAndCreatesNothing(float $storyPoints): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, storyPointsRequired: false);
        $project = $this->persistProject('Website');

        try {
            $this->creation->create($alice, new TaskCreationCommand(
                title: 'Badly estimated',
                teamId: (int) $team->getId(),
                typeId: (int) $type->getId(),
                projectId: $project->getId(),
                storyPoints: $storyPoints,
            ));
            self::fail('InvalidStoryPointsException expected.');
        } catch (InvalidStoryPointsException) {
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM task WHERE team_id = ?', [$team->getId()]));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array{Developer, Task} a managed task (story points as given) and its creator
     */
    private function taskWithStoryPoints(?float $storyPoints): array
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type, storyPointsRequired: true);
        $project = $this->persistProject('Website');
        $task = new Task('Estimate me', $project, $this->managedTeam($team), $this->managedType($type), $this->managed($alice));
        $task->setStoryPoints($storyPoints);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return [$this->managed($alice), $task];
    }

    private function editing(): TaskEditing
    {
        return self::getContainer()->get(TaskEditing::class);
    }

    private function reloaded(Task $task): Task
    {
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Task::class, $task->getId());
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = self::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, self::PASSWORD);
    }

    private function persistTeam(string $name): Team
    {
        $team = new Team($name);
        $this->entityManager->persist($team);
        $this->entityManager->flush();

        return $team;
    }

    /** Project names get a random suffix: they are unique (case-insensitively). */
    private function persistProject(string $name): Project
    {
        $project = new Project($name.' '.$this->suffix);
        $this->entityManager->persist($project);
        $this->entityManager->flush();

        return $project;
    }

    /** Type names get a random suffix so that they never collide with seeded or other types. */
    private function persistType(string $name): TaskType
    {
        $type = new TaskType($name.' '.$this->suffix);
        $this->entityManager->persist($type);
        $this->entityManager->flush();

        return $type;
    }

    private function persistAssociation(Team $team, TaskType $type, bool $storyPointsRequired): void
    {
        $association = new TeamTaskType($this->managedTeam($team), $this->managedType($type));
        $association->changeStoryPointsRequired($storyPointsRequired);
        $this->entityManager->persist($association);
        $this->entityManager->flush();
    }

    private function managed(Developer $developer): Developer
    {
        if ($this->entityManager->contains($developer)) {
            return $developer;
        }
        $managed = $this->entityManager->find(Developer::class, $developer->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function managedTeam(Team $team): Team
    {
        if ($this->entityManager->contains($team)) {
            return $team;
        }
        $managed = $this->entityManager->find(Team::class, $team->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function managedType(TaskType $type): TaskType
    {
        if ($this->entityManager->contains($type)) {
            return $type;
        }
        $managed = $this->entityManager->find(TaskType::class, $type->getId());
        self::assertNotNull($managed);

        return $managed;
    }
}
