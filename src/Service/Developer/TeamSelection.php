<?php

namespace App\Service\Developer;

use App\Entity\Developer;
use App\Entity\Team;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The team a developer selected in the SPA (kept across logins). Any team, archived ones
 * included (consultation mode, TASK 150), may be selected, membership is not required; null clears
 * the selection. Archiving a team resets the selections of the team (TeamManagement::archive).
 */
final readonly class TeamSelection
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function select(Developer $developer, ?Team $team): void
    {
        $developer->selectTeam($team);
        $this->entityManager->flush();
    }
}
