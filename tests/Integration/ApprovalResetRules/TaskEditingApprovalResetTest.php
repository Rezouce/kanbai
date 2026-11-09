<?php

namespace App\Tests\Integration\ApprovalResetRules;

use App\Domain\Task\Exception\InvalidTaskProjectException;
use App\Domain\Task\Exception\InvalidTaskTypeException;
use App\Domain\Task\Exception\TaskLockedInActiveSprintException;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Task\ReadyForWork;
use App\Service\Task\TaskEditCommand;
use App\Service\Task\TaskEditing;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 031: approval reset rules applied by the task editing use case (App\Service\Task\TaskEditing).
 *
 * Contract:
 * - "Reset" = ALL the approvals of the task are removed, through the single implementation
 *   App\Service\Task\ApprovalReset::afterContentChange(): only when the task is Ready for work
 *   (ReadyForWork::isReady) AND in the backlog (not in an active sprint) at the moment of the change.
 * - TaskEditing::edit(): an ACTUAL change of the title, the description, the DoD or the story points
 *   resets the approvals. A value equal to the current one (title equal after trim, identical JSON
 *   document, same story points, null for an already empty field) is not a change: no reset.
 * - TaskEditCommand gets two more optional constructor arguments, null = unchanged (a task always
 *   has a project and a type, so null never clears them):
 *     ?int $projectId = null, ?int $typeId = null
 *   and the named constructors TaskEditCommand::project(int $projectId) and
 *   TaskEditCommand::type(int $typeId) (changing only that field).
 *   - projectId: an existing, active (not archived) project, else
 *     App\Domain\Task\Exception\InvalidTaskProjectException;
 *   - typeId: an existing, non-deleted type associated with the task's team, else
 *     App\Domain\Task\Exception\InvalidTaskTypeException;
 *   - both keep the approvals (never reset); readiness is re-evaluated on the fly with the rules of
 *     the new (team, type) association (ReadyForWork, nothing stored).
 *   - on any exception nothing is changed (the other fields of the same command included).
 * - A task in an active sprint is locked: edit() with any field throws
 *   App\Domain\Task\Exception\TaskLockedInActiveSprintException (a \DomainException); nothing is
 *   changed, approvals kept. A task whose sprint is closed (back in the backlog) is editable again
 *   and follows the reset rules.
 * - TASK 115: "Ready for work" is evaluated BEFORE any change of the operation. A content change
 *   resets the approvals iff the task was ready (and in the backlog) before the operation,
 *   whatever the type change of the same command (the new type may make it not ready, or ready).
 *   A type change alone keeps the approvals; the tag follows the new type.
 */
final class TaskEditingApprovalResetTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private TaskEditing $editing;
    private string $suffix;
    private int $aliceId;
    private Developer $bob;
    private Developer $carol;
    private Developer $dave;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->editing = self::getContainer()->get(TaskEditing::class);
        $this->suffix = bin2hex(random_bytes(4));

        $this->aliceId = (int) $this->newDeveloper('alice', 'Alice')->getId();
        $this->bob = $this->newDeveloper('bob', 'Bob');
        $this->carol = $this->newDeveloper('carol', 'Carol');
        $this->dave = $this->newDeveloper('dave', 'Dave');
    }

    // ---------------------------------------------------------------- actual content changes reset

    /**
     * @return iterable<string, array{\Closure(): TaskEditCommand}>
     */
    public static function contentChanges(): iterable
    {
        yield 'title' => [static fn (): TaskEditCommand => new TaskEditCommand(title: 'Fix the signup page')];
        yield 'description' => [static fn (): TaskEditCommand => new TaskEditCommand(description: self::doc('New description'), descriptionProvided: true)];
        yield 'description cleared' => [static fn (): TaskEditCommand => new TaskEditCommand(description: null, descriptionProvided: true)];
        yield 'dod' => [static fn (): TaskEditCommand => new TaskEditCommand(dod: self::doc('New DoD'), dodProvided: true)];
        yield 'dod cleared' => [static fn (): TaskEditCommand => new TaskEditCommand(dod: null, dodProvided: true)];
        yield 'story points' => [static fn (): TaskEditCommand => TaskEditCommand::storyPoints(5.0)];
        yield 'story points cleared' => [static fn (): TaskEditCommand => TaskEditCommand::storyPoints(null)];
    }

    /**
     * @param \Closure(): TaskEditCommand $command
     */
    #[DataProvider('contentChanges')]
    public function testAnActualContentChangeResetsTheApprovalsOfAReadyTaskInTheBacklog(\Closure $command): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob, $this->carol]);

        $this->editing->edit($task, $this->alice(), $command());

        self::assertSame(0, $task->countApprovals(), 'The in-memory task must reflect the reset.');
        self::assertSame(0, $this->storedApprovals($task));
    }

    /**
     * @param \Closure(): TaskEditCommand $command
     */
    #[DataProvider('contentChanges')]
    public function testAnActualContentChangeKeepsTheApprovalsOfATaskThatIsNotReady(\Closure $command): void
    {
        $task = $this->newTask(requiredApprovals: 3, approvers: [$this->bob, $this->carol]);

        $this->editing->edit($task, $this->alice(), $command());

        self::assertSame(2, $this->storedApprovals($task));
    }

    public function testAContentChangeKeepsTheApprovalsOfABlockedTask(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob], blocked: true);

        $this->editing->edit($task, $this->alice(), new TaskEditCommand(title: 'Fix the signup page'));

        self::assertSame('Fix the signup page', $this->storedTitle($task));
        self::assertSame(1, $this->storedApprovals($task));
    }

    public function testTheContentChangeIsAppliedAlongWithTheReset(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob]);

        $this->editing->edit($task, $this->alice(), new TaskEditCommand(title: 'Fix the signup page', storyPoints: 8.0, storyPointsProvided: true));

        self::assertSame('Fix the signup page', $this->storedTitle($task));
        self::assertSame(8.0, (float) $this->connection->fetchOne('SELECT story_points FROM task WHERE id = ?', [$task->getId()]));
        self::assertSame(0, $this->storedApprovals($task));
    }

    // ---------------------------------------------------------------- same values: no reset

    /**
     * Values equal to those of newTask() (title "Fix the login page", description doc('Old
     * description'), DoD doc('Old DoD'), story points 3.5).
     *
     * @return iterable<string, array{\Closure(): TaskEditCommand}>
     */
    public static function sameValues(): iterable
    {
        yield 'empty command' => [static fn (): TaskEditCommand => new TaskEditCommand()];
        yield 'same title' => [static fn (): TaskEditCommand => new TaskEditCommand(title: 'Fix the login page')];
        yield 'same title after trim' => [static fn (): TaskEditCommand => new TaskEditCommand(title: "  Fix the login page \n")];
        yield 'same description' => [static fn (): TaskEditCommand => new TaskEditCommand(description: self::doc('Old description'), descriptionProvided: true)];
        yield 'same dod' => [static fn (): TaskEditCommand => new TaskEditCommand(dod: self::doc('Old DoD'), dodProvided: true)];
        yield 'same story points' => [static fn (): TaskEditCommand => TaskEditCommand::storyPoints(3.5)];
        yield 'everything the same' => [static fn (): TaskEditCommand => new TaskEditCommand(
            title: 'Fix the login page',
            description: self::doc('Old description'),
            descriptionProvided: true,
            dod: self::doc('Old DoD'),
            dodProvided: true,
            storyPoints: 3.5,
            storyPointsProvided: true,
        )];
    }

    /**
     * @param \Closure(): TaskEditCommand $command
     */
    #[DataProvider('sameValues')]
    public function testSendingTheCurrentValuesDoesNotResetTheApprovals(\Closure $command): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob, $this->carol]);

        $this->editing->edit($task, $this->alice(), $command());

        self::assertSame(2, $task->countApprovals());
        self::assertSame(2, $this->storedApprovals($task));
    }

    public function testClearingAnAlreadyEmptyFieldDoesNotResetTheApprovals(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob], description: null, dod: null, storyPoints: null);

        $this->editing->edit($task, $this->alice(), new TaskEditCommand(
            description: null,
            descriptionProvided: true,
            dod: null,
            dodProvided: true,
            storyPoints: null,
            storyPointsProvided: true,
        ));

        self::assertSame(1, $this->storedApprovals($task));
    }

    public function testAnIntegralStoryPointsValueEqualToTheCurrentOneDoesNotResetTheApprovals(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob], storyPoints: 5.0);

        $this->editing->edit($task, $this->alice(), TaskEditCommand::storyPoints(5));

        self::assertSame(1, $this->storedApprovals($task));
    }

    // ---------------------------------------------------------------- project change

    public function testAProjectChangeKeepsTheApprovals(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob, $this->carol]);
        $other = $this->newProject('Other');

        $this->editing->edit($task, $this->alice(), TaskEditCommand::project((int) $other->getId()));

        self::assertSame($other->getId(), $task->getProject()->getId());
        self::assertSame($other->getId(), (int) $this->connection->fetchOne('SELECT project_id FROM task WHERE id = ?', [$task->getId()]));
        self::assertSame(2, $this->storedApprovals($task));
    }

    public function testAProjectChangeWithTheNamedArgumentKeepsTheApprovals(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob]);
        $other = $this->newProject('Other');

        $this->editing->edit($task, $this->alice(), new TaskEditCommand(projectId: (int) $other->getId()));

        self::assertSame($other->getId(), (int) $this->connection->fetchOne('SELECT project_id FROM task WHERE id = ?', [$task->getId()]));
        self::assertSame(1, $this->storedApprovals($task));
    }

    public function testAnArchivedProjectIsRefusedAndNothingChanges(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob]);
        $projectId = $task->getProject()->getId();
        $archived = $this->newProject('Archived');
        $archived->archive();
        $this->entityManager->flush();

        try {
            $this->editing->edit($task, $this->alice(), new TaskEditCommand(title: 'Fix the signup page', projectId: (int) $archived->getId()));
            self::fail('An archived project must be refused.');
        } catch (InvalidTaskProjectException) {
        }

        $this->assertUnchanged($task, (int) $projectId, approvals: 1);
    }

    public function testAnUnknownProjectIsRefusedAndNothingChanges(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob]);
        $projectId = $task->getProject()->getId();

        try {
            $this->editing->edit($task, $this->alice(), new TaskEditCommand(title: 'Fix the signup page', projectId: 999999999));
            self::fail('An unknown project must be refused.');
        } catch (InvalidTaskProjectException) {
        }

        $this->assertUnchanged($task, (int) $projectId, approvals: 1);
    }

    // ---------------------------------------------------------------- type change

    public function testATypeChangeKeepsTheApprovalsAndReevaluatesReadiness(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob, $this->carol]);
        self::assertTrue($this->readyForWork()->isReady($task));
        $stricter = $this->newType('Stricter', $task->getTeam(), requiredApprovals: 3);

        $this->editing->edit($task, $this->alice(), TaskEditCommand::type((int) $stricter->getId()));

        self::assertSame($stricter->getId(), $task->getType()->getId());
        self::assertSame($stricter->getId(), (int) $this->connection->fetchOne('SELECT type_id FROM task WHERE id = ?', [$task->getId()]));
        self::assertSame(2, $this->storedApprovals($task));
        self::assertFalse($this->readyForWork()->isReady($task), 'The new type requires 3 approvals.');
    }

    public function testATypeChangeCanMakeATaskReadyWithItsCurrentApprovals(): void
    {
        $task = $this->newTask(requiredApprovals: 3, approvers: [$this->bob, $this->carol]);
        self::assertFalse($this->readyForWork()->isReady($task));
        $looser = $this->newType('Looser', $task->getTeam(), requiredApprovals: 2);

        $this->editing->edit($task, $this->alice(), new TaskEditCommand(typeId: (int) $looser->getId()));

        self::assertSame(2, $this->storedApprovals($task));
        self::assertTrue($this->readyForWork()->isReady($task));
    }

    public function testATypeNotAssociatedWithTheTeamIsRefusedAndNothingChanges(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob]);
        $foreign = $this->newType('Foreign', $this->newTeam('Foreign'), requiredApprovals: 0);

        try {
            $this->editing->edit($task, $this->alice(), new TaskEditCommand(title: 'Fix the signup page', typeId: (int) $foreign->getId()));
            self::fail('A type not associated with the team must be refused.');
        } catch (InvalidTaskTypeException) {
        }

        $this->assertUnchanged($task, (int) $task->getProject()->getId(), approvals: 1);
        self::assertNotSame($foreign->getId(), (int) $this->connection->fetchOne('SELECT type_id FROM task WHERE id = ?', [$task->getId()]));
    }

    public function testADeletedTypeIsRefusedAndNothingChanges(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob]);
        $deleted = $this->newType('Deleted', $task->getTeam(), requiredApprovals: 0);
        $deleted->markAsDeleted();
        $this->entityManager->flush();

        try {
            $this->editing->edit($task, $this->alice(), new TaskEditCommand(title: 'Fix the signup page', typeId: (int) $deleted->getId()));
            self::fail('A deleted type must be refused.');
        } catch (InvalidTaskTypeException) {
        }

        $this->assertUnchanged($task, (int) $task->getProject()->getId(), approvals: 1);
        self::assertNotSame($deleted->getId(), (int) $this->connection->fetchOne('SELECT type_id FROM task WHERE id = ?', [$task->getId()]));
    }

    public function testAnUnknownTypeIsRefused(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob]);

        $this->expectException(InvalidTaskTypeException::class);

        $this->editing->edit($task, $this->alice(), TaskEditCommand::type(999999999));
    }

    // ---------------------------------------------------------------- TASK 115: content + type together

    /**
     * TASK 115, scenario A: readiness is evaluated BEFORE any change. A task ready with its
     * current type (1 required, 1 received) whose title and type change together (the new type
     * requires 2) was ready before the operation: the approvals are reset, although the task
     * would not be ready with the new type.
     */
    public function testATitleAndTypeChangeResetsTheApprovalsOfATaskThatWasReadyBefore(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob]);
        self::assertTrue($this->readyForWork()->isReady($task));
        $stricter = $this->newType('Stricter', $task->getTeam(), requiredApprovals: 2);

        $this->editing->edit($task, $this->alice(), new TaskEditCommand(title: 'Fix the signup page', typeId: (int) $stricter->getId()));

        self::assertSame('Fix the signup page', $this->storedTitle($task));
        self::assertSame($stricter->getId(), (int) $this->connection->fetchOne('SELECT type_id FROM task WHERE id = ?', [$task->getId()]));
        self::assertSame(0, $task->countApprovals(), 'The in-memory task must reflect the reset.');
        self::assertSame(0, $this->storedApprovals($task));
        self::assertFalse($this->readyForWork()->isReady($task));
    }

    /**
     * TASK 115, scenario B: a task NOT ready with its current type (2 required, 1 received) whose
     * title and type change together (the new type requires 1) was not ready before the
     * operation: no reset, the approvals are kept and the task becomes ready with the new type.
     */
    public function testATitleAndTypeChangeKeepsTheApprovalsOfATaskThatWasNotReadyBefore(): void
    {
        $task = $this->newTask(requiredApprovals: 2, approvers: [$this->bob]);
        self::assertFalse($this->readyForWork()->isReady($task));
        $looser = $this->newType('Looser', $task->getTeam(), requiredApprovals: 1);

        $this->editing->edit($task, $this->alice(), new TaskEditCommand(title: 'Fix the signup page', typeId: (int) $looser->getId()));

        self::assertSame('Fix the signup page', $this->storedTitle($task));
        self::assertSame($looser->getId(), (int) $this->connection->fetchOne('SELECT type_id FROM task WHERE id = ?', [$task->getId()]));
        self::assertSame(1, $task->countApprovals());
        self::assertSame(1, $this->storedApprovals($task));
        self::assertTrue($this->readyForWork()->isReady($task), 'Readiness follows the new type (1 required, 1 received).');
    }

    public function testATitleAndTypeChangeResetsTheApprovalsOfATaskReadyBeforeAndAfter(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob, $this->carol]);
        $looser = $this->newType('Looser', $task->getTeam(), requiredApprovals: 0);

        $this->editing->edit($task, $this->alice(), new TaskEditCommand(title: 'Fix the signup page', typeId: (int) $looser->getId()));

        self::assertSame(0, $this->storedApprovals($task));
    }

    public function testADescriptionAndTypeChangeKeepsTheApprovalsOfATaskNotReadyBeforeNorAfter(): void
    {
        $task = $this->newTask(requiredApprovals: 3, approvers: [$this->bob]);
        $stricter = $this->newType('Stricter', $task->getTeam(), requiredApprovals: 2);

        $this->editing->edit($task, $this->alice(), new TaskEditCommand(description: self::doc('New description'), descriptionProvided: true, typeId: (int) $stricter->getId()));

        self::assertSame(1, $this->storedApprovals($task));
    }

    /**
     * [required by the current type, required by the new type, ready before, ready after]; 1 approval received.
     *
     * @return iterable<string, array{int, int, bool, bool}>
     */
    public static function typeOnlyChanges(): iterable
    {
        yield 'ready -> not ready' => [1, 2, true, false];
        yield 'not ready -> ready' => [2, 1, false, true];
        yield 'ready -> ready' => [1, 0, true, true];
    }

    /**
     * TASK 115: a type change alone never resets; the approvals are kept and the Ready for work
     * tag is re-evaluated with the new (team, type) rule.
     */
    #[DataProvider('typeOnlyChanges')]
    public function testATypeOnlyChangeKeepsTheApprovalsAndReevaluatesTheReadyTag(int $currentRequired, int $newRequired, bool $readyBefore, bool $readyAfter): void
    {
        $task = $this->newTask(requiredApprovals: $currentRequired, approvers: [$this->bob]);
        self::assertSame($readyBefore, $this->readyForWork()->isReady($task));
        $other = $this->newType('Other', $task->getTeam(), requiredApprovals: $newRequired);

        $this->editing->edit($task, $this->alice(), TaskEditCommand::type((int) $other->getId()));

        self::assertSame('Fix the login page', $this->storedTitle($task));
        self::assertSame($other->getId(), (int) $this->connection->fetchOne('SELECT type_id FROM task WHERE id = ?', [$task->getId()]));
        self::assertSame(1, $task->countApprovals());
        self::assertSame(1, $this->storedApprovals($task));
        self::assertSame($readyAfter, $this->readyForWork()->isReady($task));
    }

    // ---------------------------------------------------------------- active sprint lock

    /**
     * @return iterable<string, array{\Closure(self, Task): TaskEditCommand}>
     */
    public static function anyChange(): iterable
    {
        yield 'title' => [static fn (self $test, Task $task): TaskEditCommand => new TaskEditCommand(title: 'Fix the signup page')];
        yield 'description' => [static fn (self $test, Task $task): TaskEditCommand => new TaskEditCommand(description: self::doc('New description'), descriptionProvided: true)];
        yield 'dod' => [static fn (self $test, Task $task): TaskEditCommand => new TaskEditCommand(dod: self::doc('New DoD'), dodProvided: true)];
        yield 'story points' => [static fn (self $test, Task $task): TaskEditCommand => TaskEditCommand::storyPoints(8.0)];
        yield 'project' => [static fn (self $test, Task $task): TaskEditCommand => TaskEditCommand::project((int) $test->newProject('Other')->getId())];
        yield 'type' => [static fn (self $test, Task $task): TaskEditCommand => TaskEditCommand::type((int) $test->newType('Sibling', $task->getTeam(), requiredApprovals: 0)->getId())];
    }

    /**
     * @param \Closure(self, Task): TaskEditCommand $command
     */
    #[DataProvider('anyChange')]
    public function testATaskInAnActiveSprintIsLocked(\Closure $command): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob, $this->carol], inActiveSprint: true);
        $projectId = (int) $task->getProject()->getId();
        $typeId = (int) $task->getType()->getId();
        $built = $command($this, $task);

        try {
            $this->editing->edit($task, $this->alice(), $built);
            self::fail('A task in an active sprint must be locked.');
        } catch (TaskLockedInActiveSprintException $e) {
            self::assertInstanceOf(\DomainException::class, $e);
        }

        $this->assertUnchanged($task, $projectId, approvals: 2);
        self::assertSame($typeId, (int) $this->connection->fetchOne('SELECT type_id FROM task WHERE id = ?', [$task->getId()]));
        self::assertSame(3.5, (float) $this->connection->fetchOne('SELECT story_points FROM task WHERE id = ?', [$task->getId()]));
        self::assertSame(self::doc('Old DoD'), json_decode((string) $this->connection->fetchOne('SELECT dod FROM task WHERE id = ?', [$task->getId()]), true));
    }

    public function testATaskWhoseSprintIsClosedIsEditableAndFollowsTheResetRules(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob], inActiveSprint: true);
        $sprint = $this->entityManager->getRepository(Sprint::class)->findOneBy(['team' => $task->getTeam()]);
        self::assertNotNull($sprint);
        $sprint->close();
        $this->entityManager->flush();

        $this->editing->edit($task, $this->alice(), new TaskEditCommand(title: 'Fix the signup page'));

        self::assertSame('Fix the signup page', $this->storedTitle($task));
        self::assertSame(0, $this->storedApprovals($task));
    }

    public function testAProjectChangeOfATaskWhoseSprintIsClosedKeepsTheApprovals(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob], inActiveSprint: true);
        $sprint = $this->entityManager->getRepository(Sprint::class)->findOneBy(['team' => $task->getTeam()]);
        self::assertNotNull($sprint);
        $sprint->close();
        $this->entityManager->flush();
        $other = $this->newProject('Other');

        $this->editing->edit($task, $this->alice(), TaskEditCommand::project((int) $other->getId()));

        self::assertSame($other->getId(), (int) $this->connection->fetchOne('SELECT project_id FROM task WHERE id = ?', [$task->getId()]));
        self::assertSame(1, $this->storedApprovals($task));
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string, mixed> */
    private static function doc(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    }

    private function newDeveloper(string $local, string $name): Developer
    {
        $developer = new Developer(sprintf('%s-031-%s@example.com', $local, $this->suffix), $name);
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    private function alice(): Developer
    {
        $alice = $this->entityManager->find(Developer::class, $this->aliceId);
        self::assertNotNull($alice);

        return $alice;
    }

    public function newProject(string $name): Project
    {
        $project = new Project(sprintf('Task 031 %s project %s %s', $name, $this->suffix, bin2hex(random_bytes(3))));
        $this->entityManager->persist($project);
        $this->entityManager->flush();

        return $project;
    }

    private function newTeam(string $name): Team
    {
        $team = new Team(sprintf('Task 031 %s team %s %s', $name, $this->suffix, bin2hex(random_bytes(3))));
        $this->entityManager->persist($team);
        $this->entityManager->flush();

        return $team;
    }

    public function newType(string $name, Team $team, int $requiredApprovals): TaskType
    {
        $type = new TaskType(sprintf('Task 031 %s type %s %s', $name, $this->suffix, bin2hex(random_bytes(3))));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $this->entityManager->persist($type);
        $this->entityManager->persist($association);
        $this->entityManager->flush();

        return $type;
    }

    /**
     * A task "Fix the login page" created by Alice, whose type is associated with its own team with
     * the given rule. The entity manager is cleared and the task reloaded, as in a real request
     * (documents and story points come back from the database).
     *
     * @param list<Developer>           $approvers
     * @param array<string, mixed>|null $description
     * @param array<string, mixed>|null $dod
     */
    private function newTask(
        int $requiredApprovals,
        array $approvers = [],
        bool $inActiveSprint = false,
        bool $blocked = false,
        ?array $description = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Old description']]]]],
        ?array $dod = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Old DoD']]]]],
        ?float $storyPoints = 3.5,
    ): Task {
        $project = $this->newProject('Main');
        $team = $this->newTeam('Main');
        $type = $this->newType('Main', $team, $requiredApprovals);
        $task = new Task('Fix the login page', $project, $team, $type, $this->alice());
        $task->setDescription($description);
        $task->setDod($dod);
        $task->setStoryPoints($storyPoints);
        $this->entityManager->persist($task);
        foreach ($approvers as $approver) {
            $task->approve($this->entityManager->find(Developer::class, $approver->getId()) ?? $approver);
        }
        if ($blocked) {
            $task->block($this->entityManager->find(Developer::class, $this->dave->getId()) ?? $this->dave, 'Waiting for the customer');
        }
        if ($inActiveSprint) {
            $sprint = new Sprint($team, 1, 'Sprint 1 - '.$this->suffix.' '.bin2hex(random_bytes(3)));
            $this->entityManager->persist($sprint);
            $this->entityManager->persist(SprintOccurrence::planned($sprint, $task, null));
        }
        $this->entityManager->flush();
        $id = $task->getId();
        $this->entityManager->clear();

        $reloaded = $this->entityManager->find(Task::class, $id);
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    private function assertUnchanged(Task $task, int $projectId, int $approvals): void
    {
        self::assertSame('Fix the login page', $this->storedTitle($task));
        self::assertSame(self::doc('Old description'), json_decode((string) $this->connection->fetchOne('SELECT description FROM task WHERE id = ?', [$task->getId()]), true));
        self::assertSame($projectId, (int) $this->connection->fetchOne('SELECT project_id FROM task WHERE id = ?', [$task->getId()]));
        self::assertSame($approvals, $this->storedApprovals($task));
    }

    private function storedTitle(Task $task): string
    {
        return (string) $this->connection->fetchOne('SELECT title FROM task WHERE id = ?', [$task->getId()]);
    }

    private function storedApprovals(Task $task): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM approval WHERE task_id = ?', [$task->getId()]);
    }

    private function readyForWork(): ReadyForWork
    {
        return self::getContainer()->get(ReadyForWork::class);
    }
}
