<?php

namespace App\Tests\Functional\Journeys;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Team;
use App\Entity\TaskType;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\ORM\EntityManagerInterface;

/**
 * TASK 074: shared fixtures of the end-to-end journeys (API and MCP).
 *
 * Teams, types, projects and their association rules are persisted directly (there is no
 * journey to test for them here); every business action of a journey goes through the HTTP
 * API or the MCP endpoint, as a real client would.
 *
 * The using class defines the constant PASSWORD and the property $suffix (unique names).
 */
trait JourneyFixturesTrait
{
    /**
     * @return array{0: Team, 1: TaskType}
     */
    private function newTeamAndType(string $label, int $requiredApprovals): array
    {
        $team = new Team($label.' team '.$this->suffix);
        $type = new TaskType($label.' type '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $association->changeStoryPointsRequired(false);

        $this->entityManager()->persist($team);
        $this->entityManager()->persist($type);
        $this->entityManager()->persist($association);
        $this->entityManager()->flush();

        return [$team, $type];
    }

    private function newProject(string $label): Project
    {
        $project = new Project($label.' project '.$this->suffix);
        $this->entityManager()->persist($project);
        $this->entityManager()->flush();

        return $project;
    }

    /**
     * Registers a developer (active, with an MCP token) and makes them a member of the teams.
     */
    private function developer(string $email, string $name, Team ...$teams): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);
        $developer = $registration->register($email, $name, self::PASSWORD);

        foreach ($teams as $team) {
            $team = $this->entityManager()->find(Team::class, $team->getId());
            self::assertNotNull($team);
            $team->addMember($developer);
        }
        $this->entityManager()->flush();

        return $developer;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function responseJson(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * A TipTap document with one paragraph.
     *
     * @return array<string, mixed>
     */
    private function doc(string $text): array
    {
        return [
            'type' => 'doc',
            'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]],
        ];
    }
}
