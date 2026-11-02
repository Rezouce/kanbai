<?php

namespace App\Tests\Unit\Approval;

use App\Domain\Task\Exception\CreatorCannotApproveException;
use App\Entity\Approval;
use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use PHPUnit\Framework\TestCase;

final class TaskApprovalTest extends TestCase
{
    private Developer $creator;
    private Developer $alice;
    private Developer $bob;
    private Developer $carol;
    private Task $task;

    protected function setUp(): void
    {
        $this->creator = new Developer('creator@example.com', 'Creator');
        $this->alice = new Developer('alice@example.com', 'Alice');
        $this->bob = new Developer('bob@example.com', 'Bob');
        $this->carol = new Developer('carol@example.com', 'Carol');
        $this->task = new Task('Fix the login page', new Project('Kanbai'), new Team('Core'), new TaskType('Bugfix'), $this->creator);
    }

    /**
     * @return list<string>
     */
    private static function approverEmails(Task $task): array
    {
        return array_map(static fn (Developer $developer): string => $developer->getEmail(), $task->getApprovers());
    }

    public function testNewTaskHasNoApproval(): void
    {
        self::assertSame([], $this->task->getApprovers());
        self::assertSame(0, $this->task->countApprovals());
        self::assertFalse($this->task->hasApprovalFrom($this->alice));
        self::assertFalse($this->task->hasApprovalFrom($this->creator));
    }

    public function testDevelopersCanApproveAndApproversAreListedInApprovalOrder(): void
    {
        $this->task->approve($this->bob);
        $this->task->approve($this->alice);
        $this->task->approve($this->carol);

        self::assertSame(['bob@example.com', 'alice@example.com', 'carol@example.com'], self::approverEmails($this->task));
        self::assertSame($this->bob, $this->task->getApprovers()[0]);
        self::assertSame(3, $this->task->countApprovals());
        self::assertTrue($this->task->hasApprovalFrom($this->alice));
        self::assertTrue($this->task->hasApprovalFrom($this->bob));
        self::assertTrue($this->task->hasApprovalFrom($this->carol));
    }

    public function testCreatorCannotApproveTheirOwnTask(): void
    {
        try {
            $this->task->approve($this->creator);
            self::fail('The creator must not be able to approve their own task.');
        } catch (CreatorCannotApproveException $exception) {
            self::assertInstanceOf(\DomainException::class, $exception);
        }

        self::assertFalse($this->task->hasApprovalFrom($this->creator));
        self::assertSame([], $this->task->getApprovers());
        self::assertSame(0, $this->task->countApprovals());
    }

    public function testRejectedCreatorApprovalLeavesExistingApprovalsUntouched(): void
    {
        $this->task->approve($this->alice);

        try {
            $this->task->approve($this->creator);
            self::fail('The creator must not be able to approve their own task.');
        } catch (CreatorCannotApproveException) {
        }

        self::assertSame(['alice@example.com'], self::approverEmails($this->task));
        self::assertSame(1, $this->task->countApprovals());
    }

    public function testApprovingTwiceIsIdempotentAndKeepsTheOriginalOrder(): void
    {
        $this->task->approve($this->alice);
        $this->task->approve($this->bob);
        $this->task->approve($this->alice);

        self::assertSame(['alice@example.com', 'bob@example.com'], self::approverEmails($this->task));
        self::assertSame(2, $this->task->countApprovals());
    }

    public function testWithdrawRemovesOnlyThatDevelopersApproval(): void
    {
        $this->task->approve($this->alice);
        $this->task->approve($this->bob);
        $this->task->approve($this->carol);

        $this->task->withdrawApproval($this->bob);

        self::assertSame(['alice@example.com', 'carol@example.com'], self::approverEmails($this->task));
        self::assertFalse($this->task->hasApprovalFrom($this->bob));
        self::assertTrue($this->task->hasApprovalFrom($this->alice));
        self::assertTrue($this->task->hasApprovalFrom($this->carol));
        self::assertSame(2, $this->task->countApprovals());
    }

    public function testWithdrawingWithoutApprovalIsANoOp(): void
    {
        $this->task->approve($this->alice);

        $this->task->withdrawApproval($this->bob);
        $this->task->withdrawApproval($this->creator);

        self::assertSame(['alice@example.com'], self::approverEmails($this->task));
        self::assertSame(1, $this->task->countApprovals());
    }

    public function testWithdrawingTwiceIsANoOp(): void
    {
        $this->task->approve($this->alice);
        $this->task->approve($this->bob);

        $this->task->withdrawApproval($this->alice);
        $this->task->withdrawApproval($this->alice);

        self::assertSame(['bob@example.com'], self::approverEmails($this->task));
        self::assertSame(1, $this->task->countApprovals());
    }

    public function testApprovingAgainAfterWithdrawingPutsTheDeveloperLast(): void
    {
        $this->task->approve($this->alice);
        $this->task->approve($this->bob);

        $this->task->withdrawApproval($this->alice);
        $this->task->approve($this->alice);

        self::assertSame(['bob@example.com', 'alice@example.com'], self::approverEmails($this->task));
        self::assertSame(2, $this->task->countApprovals());
    }

    public function testDeactivatedDeveloperKeepsTheirApprovalAndItIsStillCounted(): void
    {
        $this->task->approve($this->alice);
        $this->task->approve($this->bob);

        $this->alice->deactivate();

        self::assertFalse($this->alice->isActive());
        self::assertTrue($this->task->hasApprovalFrom($this->alice));
        self::assertSame(['alice@example.com', 'bob@example.com'], self::approverEmails($this->task));
        self::assertSame(2, $this->task->countApprovals());
    }

    public function testApprovalsAreIndependentFromComments(): void
    {
        $this->task->approve($this->alice);

        new Comment($this->task, $this->bob, ['type' => 'doc', 'content' => []]);
        new Comment($this->task, $this->alice, ['type' => 'doc', 'content' => []]);

        self::assertSame(['alice@example.com'], self::approverEmails($this->task));
        self::assertFalse($this->task->hasApprovalFrom($this->bob));
        self::assertSame(1, $this->task->countApprovals());
    }

    public function testApprovalsAreIndependentFromAssignments(): void
    {
        $this->task->approve($this->alice);
        $this->task->assign($this->bob);

        self::assertFalse($this->task->isAssignedTo($this->alice));
        self::assertFalse($this->task->hasApprovalFrom($this->bob));

        $this->task->withdrawApproval($this->alice);
        $this->task->unassign($this->bob);
        $this->task->assign($this->alice);

        self::assertFalse($this->task->hasApprovalFrom($this->alice));
        self::assertSame(0, $this->task->countApprovals());
    }

    public function testApprovalStoresTaskDeveloperAndApprovalDateInUtc(): void
    {
        $approvedAt = new \DateTimeImmutable('2026-03-15 10:30:00.123456', new \DateTimeZone('Europe/Paris'));

        $approval = new Approval($this->task, $this->alice, $approvedAt);

        self::assertNull($approval->getId());
        self::assertSame($this->task, $approval->getTask());
        self::assertSame($this->alice, $approval->getDeveloper());
        self::assertSame('UTC', $approval->getApprovedAt()->getTimezone()->getName());
        self::assertSame('2026-03-15 09:30:00.123456', $approval->getApprovedAt()->format('Y-m-d H:i:s.u'));
    }
}
