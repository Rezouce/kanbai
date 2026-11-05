<?php

namespace App\Tests\Integration\BusinessRules;

use App\Domain\TaskType\Exception\DeletedTaskTypeException;
use App\Entity\Developer;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Service\TaskType\TeamTaskTypeAssociation;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 073, type/team rules: a soft-deleted type cannot be associated with a team
 * (DeletedTaskTypeException, centralized in TeamTaskTypeAssociation); nothing is stored.
 */
final class DeletedTaskTypeAssociationTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private string $suffix;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testAssociatingASoftDeletedTypeThrowsDeletedTaskTypeException(): void
    {
        $alice = $this->developer('alice');
        $team = $this->team($alice);
        $type = new TaskType('Gone '.$this->suffix);
        $this->entityManager->persist($type);
        $type->markAsDeleted();
        $this->entityManager->flush();

        try {
            $this->association()->associate($team, $type, $alice);
            self::fail('DeletedTaskTypeException expected.');
        } catch (DeletedTaskTypeException) {
        }

        self::assertSame(0, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM team_task_type WHERE team_id = ? AND task_type_id = ?',
            [$team->getId(), $type->getId()],
        ));
    }

    public function testAnActiveTypeIsAssociated(): void
    {
        $alice = $this->developer('alice');
        $team = $this->team($alice);
        $type = new TaskType('Alive '.$this->suffix);
        $this->entityManager->persist($type);
        $this->entityManager->flush();

        $association = $this->association()->associate($team, $type, $alice);

        self::assertNotNull($association->getId());
    }

    private function developer(string $name): Developer
    {
        $developer = new Developer($name.'.'.$this->suffix.'@example.com', ucfirst($name));
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    private function team(Developer $member): Team
    {
        $team = new Team('Deleted type '.$this->suffix);
        $team->addMember($member);
        $this->entityManager->persist($team);
        $this->entityManager->flush();

        return $team;
    }

    private function association(): TeamTaskTypeAssociation
    {
        return self::getContainer()->get(TeamTaskTypeAssociation::class);
    }
}
