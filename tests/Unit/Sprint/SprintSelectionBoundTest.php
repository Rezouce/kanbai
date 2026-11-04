<?php

namespace App\Tests\Unit\Sprint;

use App\Domain\Sprint\Exception\InvalidSprintSelectionBoundException;
use App\Domain\Sprint\SprintSelectionBound;
use PHPUnit\Framework\TestCase;

/**
 * TASK 045: the selection rule of the tasks of a sprint (App\Domain\Sprint\SprintSelectionBound).
 *
 * Contract: SprintSelectionBound::select(array<int, bool> $readyByTaskId, int $boundTaskId): list<int>
 * - $readyByTaskId: the candidate tasks in backlog order (top first), task id => Ready for work.
 * - Returns the ids of the tasks from the top down to the bound (included), stopping before the
 *   first task that is not Ready for work. May be empty (the first task is not ready).
 * - InvalidSprintSelectionBoundException (App\Domain\Sprint\Exception, extends \DomainException)
 *   when the bound is not one of the candidates.
 */
final class SprintSelectionBoundTest extends TestCase
{
    /** The example of the specification: 1-3 ready, 4 not, 5 ready, 6 not. */
    private const array EXAMPLE = [1 => true, 2 => true, 3 => true, 4 => false, 5 => true, 6 => false];

    public function testClickingTheSixthTaskOfTheExampleSelectsTheFirstThree(): void
    {
        self::assertSame([1, 2, 3], SprintSelectionBound::select(self::EXAMPLE, 6));
    }

    public function testTheBoundAndTheReadyTasksAboveItAreSelected(): void
    {
        self::assertSame([1, 2], SprintSelectionBound::select(self::EXAMPLE, 2));
        self::assertSame([1, 2, 3], SprintSelectionBound::select(self::EXAMPLE, 3));
    }

    public function testTheFirstNotReadyTaskStopsTheSelection(): void
    {
        self::assertSame([1, 2, 3], SprintSelectionBound::select(self::EXAMPLE, 4));
        self::assertSame([1, 2, 3], SprintSelectionBound::select(self::EXAMPLE, 5));
    }

    public function testNothingIsSelectedWhenTheFirstTaskIsNotReady(): void
    {
        self::assertSame([], SprintSelectionBound::select([7 => false, 8 => true], 8));
    }

    public function testTheBacklogOrderIsTheOrderOfTheGivenTasks(): void
    {
        self::assertSame([30, 10], SprintSelectionBound::select([30 => true, 10 => true, 20 => false], 20));
    }

    public function testABoundOutsideTheCandidatesIsRefused(): void
    {
        $this->expectException(InvalidSprintSelectionBoundException::class);

        SprintSelectionBound::select(self::EXAMPLE, 99);
    }

    public function testTheExceptionIsADomainException(): void
    {
        self::assertTrue(is_subclass_of(InvalidSprintSelectionBoundException::class, \DomainException::class));
    }
}
