<?php

namespace App\Tests\Unit\TaskType;

use App\Domain\TaskType\Exception\InvalidRequiredApprovalsException;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TASK 007: each team/type association carries its own rules
 * (minimum number of approvals, mandatory story points).
 */
final class TeamTaskTypeRulesTest extends TestCase
{
    private static function association(): TeamTaskType
    {
        return new TeamTaskType(new Team('Backend'), new TaskType('Bugfix'));
    }

    public function testANewAssociationRequiresTwoApprovals(): void
    {
        self::assertSame(2, self::association()->getRequiredApprovals());
    }

    public function testANewAssociationRequiresStoryPoints(): void
    {
        self::assertTrue(self::association()->areStoryPointsRequired());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function validRequiredApprovals(): iterable
    {
        yield 'zero' => [0];
        yield 'one' => [1];
        yield 'default value' => [2];
        yield 'five' => [5];
    }

    #[DataProvider('validRequiredApprovals')]
    public function testRequiredApprovalsCanBeChangedToAnyIntegerGreaterThanOrEqualToZero(int $requiredApprovals): void
    {
        $association = self::association();

        $association->changeRequiredApprovals($requiredApprovals);

        self::assertSame($requiredApprovals, $association->getRequiredApprovals());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function negativeRequiredApprovals(): iterable
    {
        yield 'minus one' => [-1];
        yield 'minus ten' => [-10];
    }

    #[DataProvider('negativeRequiredApprovals')]
    public function testNegativeRequiredApprovalsAreRejectedAndTheRuleIsUnchanged(int $requiredApprovals): void
    {
        $association = self::association();
        $association->changeRequiredApprovals(3);

        try {
            $association->changeRequiredApprovals($requiredApprovals);
            self::fail('A negative number of required approvals must be rejected.');
        } catch (InvalidRequiredApprovalsException $exception) {
            self::assertInstanceOf(\DomainException::class, $exception);
        }

        self::assertSame(3, $association->getRequiredApprovals());
    }

    public function testStoryPointsCanBeMadeOptionalThenMandatoryAgain(): void
    {
        $association = self::association();

        $association->changeStoryPointsRequired(false);
        self::assertFalse($association->areStoryPointsRequired());

        $association->changeStoryPointsRequired(true);
        self::assertTrue($association->areStoryPointsRequired());
    }

    public function testTheTwoRulesAreChangedIndependently(): void
    {
        $association = self::association();

        $association->changeRequiredApprovals(0);
        self::assertTrue($association->areStoryPointsRequired());

        $association->changeStoryPointsRequired(false);
        self::assertSame(0, $association->getRequiredApprovals());
    }

    public function testRulesOfOneAssociationDoNotAffectAnotherOne(): void
    {
        $team = new Team('Backend');
        $type = new TaskType('Bugfix');
        $changed = new TeamTaskType($team, $type);
        $sameTypeOtherTeam = new TeamTaskType(new Team('Frontend'), $type);
        $sameTeamOtherType = new TeamTaskType($team, new TaskType('Feature'));

        $changed->changeRequiredApprovals(4);
        $changed->changeStoryPointsRequired(false);

        self::assertSame(2, $sameTypeOtherTeam->getRequiredApprovals());
        self::assertTrue($sameTypeOtherTeam->areStoryPointsRequired());
        self::assertSame(2, $sameTeamOtherType->getRequiredApprovals());
        self::assertTrue($sameTeamOtherType->areStoryPointsRequired());
    }
}
