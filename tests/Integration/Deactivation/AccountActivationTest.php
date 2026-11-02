<?php

namespace App\Tests\Integration\Deactivation;

use App\Domain\Developer\Exception\CannotDeactivateSelfException;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Repository\TeamRepository;
use App\Service\Developer\AccountActivation;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\McpTokenManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 017: account deactivation / reactivation, service level.
 *
 * Contract:
 * - App\Service\Developer\AccountActivation::deactivate(Developer $target, Developer $actor): void
 *   and ::reactivate(Developer $target, Developer $actor): void change the "active" flag
 *   and persist it (flush included). Both are idempotent.
 * - Deactivating oneself ($target is $actor) throws
 *   App\Domain\Developer\Exception\CannotDeactivateSelfException (a \DomainException),
 *   the account staying active (orchestrator decision: no self lock-out).
 * - A deactivated developer's MCP token no longer authenticates
 *   (McpTokenManager::findActiveDeveloperByToken() returns null); after reactivation the
 *   SAME token works again (no new token generated).
 * - No business relation is removed: team memberships, task assignments and approvals
 *   survive deactivation and reactivation, and approvals keep counting while deactivated.
 */
final class AccountActivationTest extends KernelTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testDeactivateMarksTheAccountInactive(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');

        $this->activation()->deactivate($alice, $bob);

        self::assertFalse($this->reload($alice)->isActive());
        self::assertTrue($this->reload($bob)->isActive());
    }

    public function testReactivateMarksTheAccountActiveAgain(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $this->activation()->deactivate($alice, $bob);

        $alice = $this->reload($alice);
        $bob = $this->reload($bob);
        $this->activation()->reactivate($alice, $bob);

        self::assertTrue($this->reload($alice)->isActive());
    }

    public function testDeveloperCannotDeactivateThemselves(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');

        try {
            $this->activation()->deactivate($alice, $alice);
            self::fail('Deactivating oneself must be refused.');
        } catch (CannotDeactivateSelfException $e) {
            self::assertInstanceOf(\DomainException::class, $e);
        }

        self::assertTrue($this->reload($alice)->isActive());
    }

    public function testDeactivatingAnAlreadyDeactivatedAccountIsIdempotent(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $this->activation()->deactivate($alice, $bob);

        $this->activation()->deactivate($this->reload($alice), $this->reload($bob));

        self::assertFalse($this->reload($alice)->isActive());
    }

    public function testReactivatingAnActiveAccountIsIdempotent(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');

        $this->activation()->reactivate($alice, $bob);

        self::assertTrue($this->reload($alice)->isActive());
    }

    public function testDeactivationKeepsNameEmailAndAvatar(): void
    {
        $alice = $this->register('alice@example.com', 'Alice', 'avatars/alice.png');
        $bob = $this->register('bob@example.com', 'Bob');

        $this->activation()->deactivate($alice, $bob);

        $reloaded = $this->reload($alice);
        self::assertSame('Alice', $reloaded->getName());
        self::assertSame('alice@example.com', $reloaded->getEmail());
        self::assertSame('avatars/alice.png', $reloaded->getAvatar());
    }

    public function testDeactivationInvalidatesTheMcpTokenAndReactivationRestoresTheSameOne(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $token = $this->mcpTokens()->reveal($alice);
        $tokenHash = $alice->getMcpTokenHash();
        self::assertSame($alice->getId(), $this->mcpTokens()->findActiveDeveloperByToken($token)?->getId());

        $this->activation()->deactivate($alice, $bob);
        $this->entityManager->clear();

        self::assertNull($this->mcpTokens()->findActiveDeveloperByToken($token));

        $this->activation()->reactivate($this->reload($alice), $this->reload($bob));
        $this->entityManager->clear();

        self::assertSame($alice->getId(), $this->mcpTokens()->findActiveDeveloperByToken($token)?->getId());
        $reloaded = $this->reload($alice);
        self::assertSame($tokenHash, $reloaded->getMcpTokenHash());
        self::assertSame($token, $this->mcpTokens()->reveal($reloaded));
    }

    public function testBusinessRelationsSurviveDeactivationAndReactivation(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');

        $team = new Team('Core');
        $team->addMember($alice);
        $team->addMember($bob);
        $project = new Project('Kanbai');
        $type = new TaskType('Task 017 type');
        $this->entityManager->persist($team);
        $this->entityManager->persist($project);
        $this->entityManager->persist($type);
        $task = new Task('Fix the login page', $project, $team, $type, $bob);
        $this->entityManager->persist($task);
        $this->entityManager->flush();
        $task->assign($alice);
        $task->assign($carol);
        $task->approve($alice);
        $task->approve($carol);
        $this->entityManager->flush();
        $teamId = (int) $team->getId();
        $taskId = (int) $task->getId();

        $this->activation()->deactivate($alice, $bob);

        $this->assertRelationsOfAliceAreIntact($alice, $carol, $teamId, $taskId);

        $this->activation()->reactivate($this->reload($alice), $this->reload($bob));

        $this->assertRelationsOfAliceAreIntact($alice, $carol, $teamId, $taskId);
    }

    private function assertRelationsOfAliceAreIntact(Developer $alice, Developer $carol, int $teamId, int $taskId): void
    {
        $this->entityManager->clear();
        $alice = $this->entityManager->find(Developer::class, $alice->getId());
        $carol = $this->entityManager->find(Developer::class, $carol->getId());
        $team = $this->entityManager->find(Team::class, $teamId);
        $task = $this->entityManager->find(Task::class, $taskId);
        self::assertNotNull($alice);
        self::assertNotNull($carol);
        self::assertNotNull($team);
        self::assertNotNull($task);

        self::assertTrue($team->hasMember($alice));
        self::assertSame([$teamId], array_map(
            static fn (Team $t): ?int => $t->getId(),
            $this->teams()->findByMember($alice),
        ));

        self::assertTrue($task->isAssignedTo($alice));
        self::assertSame(
            [$alice->getId(), $carol->getId()],
            array_map(static fn (Developer $d): ?int => $d->getId(), $task->getAssignees()),
        );

        self::assertTrue($task->hasApprovalFrom($alice));
        self::assertSame(2, $task->countApprovals());
    }

    private function register(string $email, string $name, ?string $avatar = null): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = self::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, self::PASSWORD, $avatar);
    }

    private function reload(Developer $developer): Developer
    {
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Developer::class, $developer->getId());
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    private function activation(): AccountActivation
    {
        return self::getContainer()->get(AccountActivation::class);
    }

    private function mcpTokens(): McpTokenManager
    {
        return self::getContainer()->get(McpTokenManager::class);
    }

    private function teams(): TeamRepository
    {
        return self::getContainer()->get(TeamRepository::class);
    }
}
