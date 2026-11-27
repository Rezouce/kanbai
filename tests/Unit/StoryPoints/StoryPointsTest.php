<?php

namespace App\Tests\Unit\StoryPoints;

use App\Domain\Task\Exception\InvalidStoryPointsException;
use App\Domain\Task\StoryPoints;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * TASK 028: the story points value rules, in a single place.
 *
 * Contract:
 * - App\Domain\Task\StoryPoints::assertValid(?float $storyPoints): void (static, pure domain):
 *   null (empty) and any finite number >= 0 are valid, decimals of any precision included, with
 *   no increment imposed (no rounding: the value is kept as given); a negative number, NAN, INF
 *   and -INF throw App\Domain\Task\Exception\InvalidStoryPointsException.
 * - Task::setStoryPoints(?float) enforces the same rules (it calls StoryPoints::assertValid()):
 *   a refused value throws InvalidStoryPointsException and leaves the current value unchanged.
 *   So no code path (creation, editing, later MCP) can store an invalid value.
 * - Whether story points are mandatory for a (team, type) is NOT checked here: that rule applies
 *   only when a task enters a sprint (TASK 049/051).
 */
final class StoryPointsTest extends TestCase
{
    /**
     * @return iterable<string, array{float|null}>
     */
    public static function validValues(): iterable
    {
        yield 'empty' => [null];
        yield 'zero' => [0.0];
        yield 'integer' => [3.0];
        yield 'half' => [0.5];
        yield 'quarter' => [0.25];
        yield 'two and a half' => [2.5];
        yield 'three decimals' => [1.333];
        yield 'one third' => [1 / 3];
        yield 'tiny' => [0.000001];
        yield 'not a multiple of 0.5' => [0.7];
        yield 'large' => [1000000.0];
        yield 'many digits' => [1234.5678901234];
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function invalidValues(): iterable
    {
        yield 'negative integer' => [-1.0];
        yield 'negative decimal' => [-0.5];
        yield 'tiny negative' => [-0.000001];
        yield 'NaN' => [\NAN];
        yield 'infinity' => [\INF];
        yield 'negative infinity' => [-\INF];
    }

    #[DataProvider('validValues')]
    public function testValidValuesAreAccepted(?float $storyPoints): void
    {
        StoryPoints::assertValid($storyPoints);

        $this->addToAssertionCount(1);
    }

    #[DataProvider('invalidValues')]
    public function testInvalidValuesAreRefused(float $storyPoints): void
    {
        $this->expectException(InvalidStoryPointsException::class);

        StoryPoints::assertValid($storyPoints);
    }

    /**
     * The refusal names the given value, NAN and infinities included, without any PHP warning
     * (PHP 8.5 warns when NAN is coerced to a string, and phpunit.dist.xml fails on warnings).
     */
    #[TestWith([\NAN, 'NAN given'])]
    #[TestWith([\INF, 'INF given'])]
    #[TestWith([-\INF, '-INF given'])]
    #[TestWith([-1.5, '-1.5 given'])]
    public function testTheRefusalNamesTheGivenValue(float $storyPoints, string $expected): void
    {
        try {
            StoryPoints::assertValid($storyPoints);
            self::fail('InvalidStoryPointsException expected.');
        } catch (InvalidStoryPointsException $e) {
            self::assertStringContainsString($expected, $e->getMessage());
        }
    }

    #[DataProvider('validValues')]
    public function testTheTaskKeepsAValidValueExactlyAsGiven(?float $storyPoints): void
    {
        $task = $this->newTask();
        $task->setStoryPoints(8.0);

        $task->setStoryPoints($storyPoints);

        self::assertSame($storyPoints, $task->getStoryPoints());
    }

    #[DataProvider('invalidValues')]
    public function testTheTaskRefusesAnInvalidValueAndKeepsTheCurrentOne(float $storyPoints): void
    {
        $task = $this->newTask();
        $task->setStoryPoints(2.5);

        try {
            $task->setStoryPoints($storyPoints);
            self::fail('InvalidStoryPointsException expected.');
        } catch (InvalidStoryPointsException) {
        }

        self::assertSame(2.5, $task->getStoryPoints());
    }

    public function testTheTaskRefusesAnInvalidValueWhenEmpty(): void
    {
        $task = $this->newTask();

        try {
            $task->setStoryPoints(-3.0);
            self::fail('InvalidStoryPointsException expected.');
        } catch (InvalidStoryPointsException) {
        }

        self::assertNull($task->getStoryPoints());
    }

    public function testTheExceptionIsADomainException(): void
    {
        try {
            StoryPoints::assertValid(-1.0);
            self::fail('InvalidStoryPointsException expected.');
        } catch (InvalidStoryPointsException $exception) {
            self::assertInstanceOf(\DomainException::class, $exception);
            self::assertNotSame('', $exception->getMessage());
        }
    }

    private function newTask(): Task
    {
        return new Task('Estimate me', new Project('Kanbai'), new Team('Core'), new TaskType('Feature'), new Developer('creator@example.com', 'Creator'));
    }
}
