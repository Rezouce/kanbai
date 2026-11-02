<?php

namespace App\Tests\Unit\Task;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use PHPUnit\Framework\TestCase;

final class TaskTest extends TestCase
{
    private Project $project;
    private Team $team;
    private TaskType $type;
    private Developer $creator;

    protected function setUp(): void
    {
        $this->project = new Project('Kanbai');
        $this->team = new Team('Core');
        $this->type = new TaskType('Bugfix');
        $this->creator = new Developer('creator@example.com', 'Creator');
    }

    private function newTask(string $title = 'Fix the login page'): Task
    {
        return new Task($title, $this->project, $this->team, $this->type, $this->creator);
    }

    /**
     * @return list<string>
     */
    private static function emails(Task $task): array
    {
        return array_map(static fn (Developer $developer): string => $developer->getEmail(), $task->getAssignees());
    }

    public function testConstructorSetsMandatoryFields(): void
    {
        $task = $this->newTask();

        self::assertNull($task->getId());
        self::assertSame('Fix the login page', $task->getTitle());
        self::assertSame($this->project, $task->getProject());
        self::assertSame($this->team, $task->getTeam());
        self::assertSame($this->type, $task->getType());
        self::assertSame($this->creator, $task->getCreator());
    }

    public function testConstructorRequiresNonNullTitleProjectTeamTypeAndCreator(): void
    {
        $parameters = new \ReflectionMethod(Task::class, '__construct')->getParameters();

        $signature = [];
        foreach ($parameters as $parameter) {
            $type = $parameter->getType();
            self::assertInstanceOf(\ReflectionNamedType::class, $type);
            self::assertFalse($type->allowsNull(), sprintf('Parameter $%s must not be nullable.', $parameter->getName()));
            self::assertFalse($parameter->isOptional(), sprintf('Parameter $%s must be mandatory.', $parameter->getName()));
            $signature[$parameter->getName()] = $type->getName();
        }

        self::assertSame([
            'title' => 'string',
            'project' => Project::class,
            'team' => Team::class,
            'type' => TaskType::class,
            'creator' => Developer::class,
        ], $signature);
    }

    public function testInitialStatusIsToDo(): void
    {
        self::assertSame(TaskStatus::ToDo, $this->newTask()->getStatus());
    }

    public function testOptionalFieldsAreEmptyByDefault(): void
    {
        $task = $this->newTask();

        self::assertNull($task->getDescription());
        self::assertNull($task->getDod());
        self::assertNull($task->getStoryPoints());
        self::assertSame([], $task->getAssignees());
    }

    public function testTaskIsNotBlockedNorArchivedByDefault(): void
    {
        $task = $this->newTask();

        self::assertFalse($task->isBlocked());
        self::assertFalse($task->isArchived());
        self::assertNull($task->getArchivedAt());
    }

    public function testBacklogPositionIsAnIntegerThatCanBeChanged(): void
    {
        $task = $this->newTask();
        self::assertIsInt($task->getBacklogPosition());

        $task->setBacklogPosition(7);
        self::assertSame(7, $task->getBacklogPosition());

        $task->setBacklogPosition(0);
        self::assertSame(0, $task->getBacklogPosition());
    }

    public function testTitleCanBeChanged(): void
    {
        $task = $this->newTask();

        $task->setTitle('Fix the logout page');

        self::assertSame('Fix the logout page', $task->getTitle());
    }

    public function testRichDescriptionAndDodCanBeSetAndCleared(): void
    {
        $description = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Some context']]],
        ]];
        $dod = ['type' => 'doc', 'content' => [
            ['type' => 'bulletList', 'content' => [
                ['type' => 'listItem', 'content' => [
                    ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Tests pass']]],
                ]],
            ]],
        ]];

        $task = $this->newTask();
        $task->setDescription($description);
        $task->setDod($dod);

        self::assertSame($description, $task->getDescription());
        self::assertSame($dod, $task->getDod());

        $task->setDescription(null);
        $task->setDod(null);

        self::assertNull($task->getDescription());
        self::assertNull($task->getDod());
    }

    public function testStoryPointsAcceptDecimalsZeroAndNull(): void
    {
        $task = $this->newTask();

        $task->setStoryPoints(2.5);
        self::assertSame(2.5, $task->getStoryPoints());

        $task->setStoryPoints(0.0);
        self::assertSame(0.0, $task->getStoryPoints());

        $task->setStoryPoints(13.0);
        self::assertSame(13.0, $task->getStoryPoints());

        $task->setStoryPoints(null);
        self::assertNull($task->getStoryPoints());
    }

    public function testTaskCanHaveSeveralAssigneesInAssignmentOrder(): void
    {
        $alice = new Developer('alice@example.com', 'Alice');
        $bob = new Developer('bob@example.com', 'Bob');
        $carol = new Developer('carol@example.com', 'Carol');
        $task = $this->newTask();

        $task->assign($bob);
        $task->assign($alice);
        $task->assign($carol);

        self::assertSame(['bob@example.com', 'alice@example.com', 'carol@example.com'], self::emails($task));
        self::assertSame($bob, $task->getAssignees()[0]);
        self::assertTrue($task->isAssignedTo($alice));
        self::assertTrue($task->isAssignedTo($bob));
        self::assertTrue($task->isAssignedTo($carol));
    }

    public function testAssigningTwiceIsIdempotentAndKeepsTheOriginalOrder(): void
    {
        $alice = new Developer('alice@example.com', 'Alice');
        $bob = new Developer('bob@example.com', 'Bob');
        $task = $this->newTask();

        $task->assign($alice);
        $task->assign($bob);
        $task->assign($alice);

        self::assertSame(['alice@example.com', 'bob@example.com'], self::emails($task));
    }

    public function testUnassignRemovesOnlyThatDeveloper(): void
    {
        $alice = new Developer('alice@example.com', 'Alice');
        $bob = new Developer('bob@example.com', 'Bob');
        $carol = new Developer('carol@example.com', 'Carol');
        $task = $this->newTask();
        $task->assign($alice);
        $task->assign($bob);
        $task->assign($carol);

        $task->unassign($bob);

        self::assertSame(['alice@example.com', 'carol@example.com'], self::emails($task));
        self::assertFalse($task->isAssignedTo($bob));
    }

    public function testUnassigningANonAssigneeIsANoOp(): void
    {
        $alice = new Developer('alice@example.com', 'Alice');
        $bob = new Developer('bob@example.com', 'Bob');
        $task = $this->newTask();
        $task->assign($alice);

        $task->unassign($bob);

        self::assertSame(['alice@example.com'], self::emails($task));
        self::assertFalse($task->isAssignedTo($bob));
    }

    public function testReassigningAfterUnassignPutsTheDeveloperLast(): void
    {
        $alice = new Developer('alice@example.com', 'Alice');
        $bob = new Developer('bob@example.com', 'Bob');
        $task = $this->newTask();
        $task->assign($alice);
        $task->assign($bob);

        $task->unassign($alice);
        $task->assign($alice);

        self::assertSame(['bob@example.com', 'alice@example.com'], self::emails($task));
    }

    public function testDeactivatedDeveloperStaysAssigned(): void
    {
        $alice = new Developer('alice@example.com', 'Alice');
        $task = $this->newTask();
        $task->assign($alice);

        $alice->deactivate();

        self::assertTrue($task->isAssignedTo($alice));
        self::assertSame(['alice@example.com'], self::emails($task));
    }

    public function testArchiveSetsTheArchivingDateInUtc(): void
    {
        $task = $this->newTask();

        $before = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $task->archive();
        $after = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        self::assertTrue($task->isArchived());
        $archivedAt = $task->getArchivedAt();
        self::assertNotNull($archivedAt);
        self::assertSame('UTC', $archivedAt->getTimezone()->getName());
        self::assertGreaterThanOrEqual($before, $archivedAt);
        self::assertLessThanOrEqual($after, $archivedAt);
    }

    public function testArchivingTwiceKeepsTheFirstArchivingDate(): void
    {
        $task = $this->newTask();
        $task->archive();
        $firstArchivedAt = $task->getArchivedAt();

        usleep(2_000);
        $task->archive();

        self::assertTrue($task->isArchived());
        self::assertEquals($firstArchivedAt, $task->getArchivedAt());
    }

    public function testArchivingKeepsTheTaskContent(): void
    {
        $alice = new Developer('alice@example.com', 'Alice');
        $task = $this->newTask();
        $task->assign($alice);
        $task->setStoryPoints(3.0);

        $task->archive();

        self::assertSame('Fix the login page', $task->getTitle());
        self::assertSame($this->project, $task->getProject());
        self::assertSame($this->team, $task->getTeam());
        self::assertSame($this->type, $task->getType());
        self::assertSame(3.0, $task->getStoryPoints());
        self::assertSame(['alice@example.com'], self::emails($task));
    }

    public function testTimestampsAreSetAtCreationInUtc(): void
    {
        $before = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $task = $this->newTask();
        $after = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        self::assertSame('UTC', $task->getCreatedAt()->getTimezone()->getName());
        self::assertSame('UTC', $task->getUpdatedAt()->getTimezone()->getName());
        self::assertGreaterThanOrEqual($before, $task->getCreatedAt());
        self::assertLessThanOrEqual($after, $task->getCreatedAt());
        self::assertGreaterThanOrEqual($task->getCreatedAt(), $task->getUpdatedAt());
    }
}
