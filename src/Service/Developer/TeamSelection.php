<?php

namespace App\Service\Developer;

use App\Entity\Developer;
use App\Entity\Team;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The team a developer selected in the SPA (kept across logins). Any active team may be
 * selected, membership is not required; null clears the selection. Callers must refuse
 * archived teams (archiving resets the selections of the team).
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
