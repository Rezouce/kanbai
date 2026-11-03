<?php

namespace App\Tests\Integration\TaskAttachments;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Repository\SprintOccurrenceRepository;
use App\Service\Task\ApprovalReset;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 029 (generalized by TASK 031): approval reset after a change of the content of a task.
 *
 * Contract:
 * - App\Service\Task\ApprovalReset::afterContentChange(Task $task): void -- removes ALL the
 *   approvals of the task iff it is Ready for work (App\Service\Task\ReadyForWork::isReady)
 *   AND in the backlog, i.e. not in an active sprint. Otherwise a no-op. The removal is
 *   persisted at the latest by the caller's next flush (the method may flush itself).
 * - App\Repository\SprintOccurrenceRepository::isInActiveSprint(Task $task): bool -- true iff
 *   the task has an occurrence in a sprint that is not closed (endedAt null).
 *
 * Fetched with static::getContainer()->get(ApprovalReset::class): it must stay available in
 * the test container (public `test.` alias under when@test in config/services.yaml).
 */
final class ApprovalResetTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private ApprovalReset $approvalReset;
    private SprintOccurrenceRepository $occurrences;
    private string $suffix;
    private Developer $alice;
    private Developer $bob;
    private Developer $carol;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->approvalReset = self::getContainer()->get(ApprovalReset::class);
        $this->occurrences = self::getContainer()->get(SprintOccurrenceRepository::class);
        $this->suffix = bin2hex(random_bytes(4));

        $this->alice = $this->newDeveloper('alice@example.com', 'Alice');
        $this->bob = $this->newDeveloper('bob@example.com', 'Bob');
        $this->carol = $this->newDeveloper('carol@example.com', 'Carol');
    }

    // ---------------------------------------------------------------- isInActiveSprint

    public function testATaskThatNeverEnteredASprintIsNotInAnActiveSprint(): void
    {
        $task = $this->newTask('Never planned', requiredApprovals: 1);

        self::assertFalse($this->occurrences->isInActiveSprint($task));
    }

    public function testATaskOfAnActiveSprintIsInAnActiveSprint(): void
    {
        $task = $this->newTask('Planned', requiredApprovals: 1);
        $this->newSprint($task->getTeam(), 1, [$task]);

        self::assertTrue($this->occurrences->isInActiveSprint($task));
    }

    public function testATaskOfAClosedSprintOnlyIsNotInAnActiveSprint(): void
    {
        $task = $this->newTask('Back to backlog', requiredApprovals: 1);
        $sprint = $this->newSprint($task->getTeam(), 1, [$task]);
        $sprint->close();
        $this->entityManager->flush();

        self::assertFalse($this->occurrences->isInActiveSprint($task));
    }

    public function testATaskOfAClosedSprintThenOfANewActiveSprintIsInAnActiveSprint(): void
    {
        $task = $this->newTask('Carried over', requiredApprovals: 1);
        $first = $this->newSprint($task->getTeam(), 1, [$task]);
        $first->close();
        $this->entityManager->flush();
        $this->newSprint($task->getTeam(), 2, [$task]);

        self::assertTrue($this->occurrences->isInActiveSprint($task));
    }

    public function testOtherTasksOfTheActiveSprintDoNotCount(): void
    {
        $inSprint = $this->newTask('In sprint', requiredApprovals: 1);
        $inBacklog = new Task('In backlog', $inSprint->getProject(), $inSprint->getTeam(), $inSprint->getType(), $this->alice);
        $this->entityManager->persist($inBacklog);
        $this->entityManager->flush();
        $this->newSprint($inSprint->getTeam(), 1, [$inSprint]);

        self::assertFalse($this->occurrences->isInActiveSprint($inBacklog));
    }

    // ---------------------------------------------------------------- afterContentChange

    public function testResetsAllTheApprovalsOfAReadyTaskInTheBacklog(): void
    {
        $task = $this->newTask('Ready', requiredApprovals: 1, approvers: [$this->bob, $this->carol]);

        $this->approvalReset->afterContentChange($task);
        $this->entityManager->flush();

        self::assertSame(0, $task->countApprovals(), 'The in-memory task must reflect the reset.');
        $this->entityManager->clear();
        self::assertSame(0, $this->countApprovals($task));
    }

    public function testResetsTheApprovalsOfAReadyTaskWhoseSprintIsClosed(): void
    {
        $task = $this->newTask('Ready again', requiredApprovals: 1, approvers: [$this->bob]);
        $sprint = $this->newSprint($task->getTeam(), 1, [$task]);
        $sprint->close();
        $this->entityManager->flush();

        $this->approvalReset->afterContentChange($task);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(0, $this->countApprovals($task));
    }

    public function testKeepsTheApprovalsOfATaskThatHasNotEnoughApprovals(): void
    {
        $task = $this->newTask('Not ready', requiredApprovals: 2, approvers: [$this->bob]);

        $this->approvalReset->afterContentChange($task);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(1, $this->countApprovals($task));
    }

    public function testKeepsTheApprovalsOfABlockedTask(): void
    {
        $task = $this->newTask('Blocked', requiredApprovals: 1, approvers: [$this->bob]);
        $task->block($this->carol, 'Waiting for the customer');
        $this->entityManager->flush();

        $this->approvalReset->afterContentChange($task);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(1, $this->countApprovals($task));
    }

    public function testKeepsTheApprovalsOfAReadyTaskInAnActiveSprint(): void
    {
        $task = $this->newTask('Sprinting', requiredApprovals: 1, approvers: [$this->bob, $this->carol]);
        $this->newSprint($task->getTeam(), 1, [$task]);

        $this->approvalReset->afterContentChange($task);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(2, $this->countApprovals($task));
    }

    public function testOnlyTheGivenTaskIsReset(): void
    {
        $task = $this->newTask('Changed', requiredApprovals: 1, approvers: [$this->bob]);
        $other = new Task('Untouched', $task->getProject(), $task->getTeam(), $task->getType(), $this->alice);
        $other->approve($this->bob);
        $this->entityManager->persist($other);
        $this->entityManager->flush();

        $this->approvalReset->afterContentChange($task);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(0, $this->countApprovals($task));
        self::assertSame(1, $this->countApprovals($other));
    }

    // ---------------------------------------------------------------- helpers

    private function newDeveloper(string $email, string $name): Developer
    {
        $developer = new Developer($email, $name);
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    /**
     * A task created by Alice, whose type is associated with its (own) team with the given rule.
     *
     * @param list<Developer> $approvers
     */
    private function newTask(string $title, int $requiredApprovals, array $approvers = []): Task
    {
        $project = new Project('Task 029 reset project '.$this->suffix);
        $team = new Team('Task 029 reset team '.$this->suffix);
        $type = new TaskType('Task 029 reset type '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $task = new Task($title, $project, $team, $type, $this->alice);
        foreach ([$project, $team, $type, $association, $task] as $entity) {
            $this->entityManager->persist($entity);
        }
        foreach ($approvers as $approver) {
            $task->approve($approver);
        }
        $this->entityManager->flush();

        return $task;
    }

    /**
     * @param list<Task> $tasks
     */
    private function newSprint(Team $team, int $number, array $tasks): Sprint
    {
        $sprint = new Sprint($team, $number, sprintf('Sprint %d - %s', $number, $this->suffix));
        $this->entityManager->persist($sprint);
        foreach ($tasks as $task) {
            $this->entityManager->persist(SprintOccurrence::planned($sprint, $task, null));
        }
        $this->entityManager->flush();

        return $sprint;
    }

    private function countApprovals(Task $task): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM approval WHERE task_id = ?', [$task->getId()]);
    }
}
