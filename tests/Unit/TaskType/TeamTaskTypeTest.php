<?php

namespace App\Tests\Unit\TaskType;

use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use PHPUnit\Framework\TestCase;

final class TeamTaskTypeTest extends TestCase
{
    public function testConstructorLinksTheTeamAndTheType(): void
    {
        $team = new Team('Backend');
        $type = new TaskType('Bugfix');

        $association = new TeamTaskType($team, $type);

        self::assertNull($association->getId());
        self::assertSame($team, $association->getTeam());
        self::assertSame($type, $association->getTaskType());
    }
}
