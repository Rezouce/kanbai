<?php

namespace App\Tests\Integration\TaskCreation;

use App\Domain\Task\Exception\InvalidTaskTeamException;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Task\McpTaskCreation;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 172: the membership of the developer in the team of a task created through the MCP
 * (App\Service\Task\McpTaskCreation::create) is checked again under the team lock taken by
 * TaskCreation, on the members reloaded from the database.
 *
 * The race is simulated without threads: the team and its members are read (as the request did
 * before waiting for the lock), then a concurrent removal of the developer is committed behind the
 * back of the EntityManager (plain SQL, like TeamMembership::remove() committing first). The
 * creation must then be refused and nothing created.
 */
final class McpTaskCreationMembershipTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private McpTaskCreation $creation;
    private string $suffix;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->creation = self::getContainer()->get(McpTaskCreation::class);
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testADeveloperRemovedFromTheTeamDuringTheCreationIsRefused(): void
    {
        [$alice, $team, $type, $project] = $this->givenCore();
        // Read before the lock: the members are loaded and Alice is one of them.
        self::assertTrue($team->hasMember($alice));
        // Concurrent removal, committed while the creation waits for the team lock.
        $this->connection->executeStatement('DELETE FROM team_member WHERE team_id = ? AND developer_id = ?', [$team->getId(), $alice->getId()]);

        try {
            $this->creation->create($alice, 'Too late '.$this->suffix, (int) $team->getId(), (int) $type->getId(), (int) $project->getId(), $this->doc('Done when done.'));
            self::fail('A developer removed from the team must not create a task in it.');
        } catch (InvalidTaskTeamException) {
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM task WHERE team_id = ?', [$team->getId()]));
    }

    public function testAMemberStillCreatesTheTask(): void
    {
        [$alice, $team, $type, $project] = $this->givenCore();

        $view = $this->creation->create($alice, 'Allowed '.$this->suffix, (int) $team->getId(), (int) $type->getId(), (int) $project->getId(), $this->doc('Done when done.'));

        self::assertNotNull($this->entityManager->find(Task::class, $view->id));
    }

    /**
     * @return array{Developer, Team, TaskType, Project}
     */
    private function givenCore(): array
    {
        /** @var DeveloperRegistration $registration */
        $registration = self::getContainer()->get(DeveloperRegistration::class);
        $alice = $registration->register('alice-'.$this->suffix.'@example.com', 'Alice', 'S3cret-password!');

        $team = new Team('Core '.$this->suffix);
        $team->addMember($alice);
        $type = new TaskType('Feature '.$this->suffix);
        $project = new Project('Website '.$this->suffix);
        $this->entityManager->persist($team);
        $this->entityManager->persist($type);
        $this->entityManager->persist($project);
        $this->entityManager->persist(new TeamTaskType($team, $type));
        $this->entityManager->flush();

        return [$alice, $team, $type, $project];
    }

    /**
     * @return array<string, mixed>
     */
    private function doc(string $text): array
    {
        return ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]],
        ]];
    }
}
