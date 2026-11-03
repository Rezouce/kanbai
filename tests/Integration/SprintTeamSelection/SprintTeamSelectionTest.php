<?php

namespace App\Tests\Integration\SprintTeamSelection;

use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\TeamHasActiveSprintException;
use App\Entity\Developer;
use App\Entity\Sprint;
use App\Entity\Team;
use App\Service\Sprint\SprintTeamOption;
use App\Service\Sprint\SprintTeamSelection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 044: choosing the team of a sprint to start (App\Service\Sprint\SprintTeamSelection).
 *
 * Contract:
 * - options(Developer $developer): list<SprintTeamOption> -- every active team (archived ones are
 *   never offered), the teams the developer belongs to first, then the others; within each group
 *   by name ASC then id ASC. Membership does not restrict the list (any developer may start a
 *   sprint for any team). No team is pre-selected: the list is the same whatever team the
 *   developer selected for the backlog.
 * - SprintTeamOption is a readonly value object: public Team $team, public bool $member (the
 *   developer belongs to the team), public bool $hasActiveSprint (the team has a sprint not closed).
 * - select(int $teamId): Team -- the team a sprint may be started for, checked server-side:
 *   * InvalidSprintTeamException when the team is unknown or archived;
 *   * TeamHasActiveSprintException when the team already has an active sprint (one active
 *     sprint per team, also guaranteed by the partial unique index of TASK 011).
 *   A closed sprint does not prevent starting a new one. Both exceptions live in
 *   App\Domain\Sprint\Exception\ and extend \DomainException.
 */
final class SprintTeamSelectionTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private SprintTeamSelection $selection;
    private string $suffix;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->selection = self::getContainer()->get(SprintTeamSelection::class);
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ---------------------------------------------------------------- options

    public function testOptionsListTheDevelopersTeamsFirstThenTheOthersEachByName(): void
    {
        $developer = $this->persistDeveloper();
        $otherA = $this->persistTeam('A other');
        $memberC = $this->persistTeam('C member', $developer);
        $otherB = $this->persistTeam('B other');
        $memberD = $this->persistTeam('D member', $developer);

        $options = $this->ownOptions($developer);

        self::assertSame(
            [$memberC->getId(), $memberD->getId(), $otherA->getId(), $otherB->getId()],
            array_map(static fn (SprintTeamOption $option): ?int => $option->team->getId(), $options),
        );
        self::assertSame([true, true, false, false], array_map(static fn (SprintTeamOption $option): bool => $option->member, $options));
    }

    public function testTeamsWithTheSameNameAreOrderedById(): void
    {
        $developer = $this->persistDeveloper();
        $first = $this->persistTeam('Same');
        $second = $this->persistTeam('Same');

        $ids = array_map(static fn (SprintTeamOption $option): ?int => $option->team->getId(), $this->ownOptions($developer));

        self::assertSame([$first->getId(), $second->getId()], $ids);
    }

    public function testEveryActiveTeamIsOfferedEvenWhenTheDeveloperBelongsToNone(): void
    {
        $developer = $this->persistDeveloper();
        $teams = [$this->persistTeam('One'), $this->persistTeam('Two')];

        $options = $this->ownOptions($developer);

        self::assertCount(\count($teams), $options);
        foreach ($options as $option) {
            self::assertFalse($option->member);
        }
    }

    public function testArchivedTeamsAreNotOfferedEvenToTheirMembers(): void
    {
        $developer = $this->persistDeveloper();
        $active = $this->persistTeam('Active', $developer);
        $archived = $this->persistTeam('Archived', $developer);
        $this->persistSprint($archived, closed: true);
        $archived->archive();
        $this->entityManager->flush();

        $ids = array_map(static fn (SprintTeamOption $option): ?int => $option->team->getId(), $this->ownOptions($developer));

        self::assertSame([$active->getId()], $ids);
    }

    public function testOptionsTellWhichTeamsAlreadyHaveAnActiveSprint(): void
    {
        $developer = $this->persistDeveloper();
        $withActive = $this->persistTeam('With active');
        $withClosed = $this->persistTeam('With closed');
        $withNone = $this->persistTeam('With none');
        $this->persistSprint($withActive, closed: false);
        $this->persistSprint($withClosed, closed: true);

        $flags = [];
        foreach ($this->ownOptions($developer) as $option) {
            $flags[$option->team->getId()] = $option->hasActiveSprint;
        }

        self::assertSame([$withActive->getId() => true, $withClosed->getId() => false, $withNone->getId() => false], $flags);
    }

    public function testATeamWithAnActiveSprintIsStillListedInItsGroup(): void
    {
        $developer = $this->persistDeveloper();
        $member = $this->persistTeam('Member', $developer);
        $this->persistSprint($member, closed: false);

        $options = $this->ownOptions($developer);

        self::assertCount(1, $options);
        self::assertTrue($options[0]->member);
        self::assertTrue($options[0]->hasActiveSprint);
    }

    // ---------------------------------------------------------------- select

    public function testAnyActiveTeamWithoutActiveSprintCanBeSelectedMembershipOrNot(): void
    {
        $team = $this->persistTeam('Not mine');
        $this->persistSprint($team, closed: true);

        $selected = $this->selection->select((int) $team->getId());

        self::assertSame($team->getId(), $selected->getId());
    }

    public function testSelectingAnUnknownTeamIsRefused(): void
    {
        $this->expectException(InvalidSprintTeamException::class);

        $this->selection->select(999999999);
    }

    public function testSelectingAnArchivedTeamIsRefused(): void
    {
        $team = $this->persistTeam('Archived');
        $this->persistSprint($team, closed: true);
        $team->archive();
        $this->entityManager->flush();

        $this->expectException(InvalidSprintTeamException::class);

        $this->selection->select((int) $team->getId());
    }

    public function testSelectingATeamThatAlreadyHasAnActiveSprintIsRefused(): void
    {
        $team = $this->persistTeam('Busy');
        $this->persistSprint($team, closed: false);

        $this->expectException(TeamHasActiveSprintException::class);

        $this->selection->select((int) $team->getId());
    }

    public function testTheExceptionsAreDomainExceptions(): void
    {
        self::assertTrue(is_subclass_of(InvalidSprintTeamException::class, \DomainException::class));
        self::assertTrue(is_subclass_of(TeamHasActiveSprintException::class, \DomainException::class));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * The options of the teams created by this test (other teams of the database ignored), in
     * the returned order.
     *
     * @return list<SprintTeamOption>
     */
    private function ownOptions(Developer $developer): array
    {
        return array_values(array_filter(
            $this->selection->options($developer),
            fn (SprintTeamOption $option): bool => str_ends_with($option->team->getName(), ' '.$this->suffix),
        ));
    }

    private function persistTeam(string $name, ?Developer $member = null): Team
    {
        $team = new Team($name.' '.$this->suffix);
        if (null !== $member) {
            $team->addMember($member);
        }
        $this->entityManager->persist($team);
        $this->entityManager->flush();

        return $team;
    }

    private function persistDeveloper(): Developer
    {
        $developer = new Developer(\sprintf('dev-%s@example.com', bin2hex(random_bytes(4))), 'Dev');
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    private function persistSprint(Team $team, bool $closed): Sprint
    {
        $sprint = new Sprint($team, random_int(1, 1000000), 'Sprint '.$team->getName());
        if ($closed) {
            $sprint->close();
        }
        $this->entityManager->persist($sprint);
        $this->entityManager->flush();

        return $sprint;
    }
}
