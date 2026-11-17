<?php

namespace App\Tests\Functional\SprintTeamSelection;

use App\Entity\Developer;
use App\Entity\Sprint;
use App\Entity\Team;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 044: GET /api/sprints/team-options, the teams offered when starting a sprint (any
 * authenticated developer). Logic in App\Service\Sprint\SprintTeamSelection.
 *
 * Contract:
 * - 200 application/json: a JSON list of {"id", "name", "member", "hasActiveSprint"} (exactly
 *   these keys), every active team, the current developer's teams first ("member": true), then
 *   the others; each group by name then id. Archived teams are never listed.
 * - Nothing is pre-selected: the response is a bare list, unaffected by the team the developer
 *   selected for the backlog (PUT /api/me/selected-team).
 * - Anonymous: 401 JSON of the firewall.
 */
final class SprintTeamOptionsApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;
    private Developer $alice;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);
        $this->alice = $registration->register('alice@example.com', 'Alice', self::PASSWORD);
    }

    public function testAnonymousRequestIsRejected(): void
    {
        $this->client->request('GET', '/api/sprints/team-options');

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
    }

    public function testTheDevelopersActiveTeamsComeFirstAndArchivedTeamsAreHidden(): void
    {
        $otherA = $this->persistTeam('A other');
        $memberB = $this->persistTeam('B member', member: true);
        $otherC = $this->persistTeam('C other', activeSprint: true);
        $archivedMember = $this->persistTeam('D archived', member: true, archived: true);
        $this->loginAsAlice();

        $this->client->request('GET', '/api/sprints/team-options');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $options = $this->ownOptions();
        self::assertSame([
            ['id' => $memberB->getId(), 'name' => 'B member '.$this->suffix, 'member' => true, 'hasActiveSprint' => false],
            ['id' => $otherA->getId(), 'name' => 'A other '.$this->suffix, 'member' => false, 'hasActiveSprint' => false],
            ['id' => $otherC->getId(), 'name' => 'C other '.$this->suffix, 'member' => false, 'hasActiveSprint' => true],
        ], $options);
        self::assertNotContains($archivedMember->getId(), array_column($options, 'id'));
    }

    /**
     * TASK 184: ?includeArchived=1 also lists the archived teams (same keys, same order rule), so
     * that the backlog of an archived team knows whether it still has an active sprint to close.
     */
    public function testIncludeArchivedAlsoListsArchivedTeamsWithTheirActiveSprint(): void
    {
        $otherA = $this->persistTeam('A other');
        $archivedMember = $this->persistTeam('B archived', member: true, archived: true, activeSprint: true);
        $archivedOther = $this->persistTeam('C archived', archived: true);
        $memberD = $this->persistTeam('D member', member: true);
        $this->loginAsAlice();

        $this->client->request('GET', '/api/sprints/team-options?includeArchived=1');

        self::assertResponseStatusCodeSame(200);
        $options = $this->ownOptions();
        self::assertSame([
            ['id' => $archivedMember->getId(), 'name' => 'B archived '.$this->suffix, 'member' => true, 'hasActiveSprint' => true],
            ['id' => $memberD->getId(), 'name' => 'D member '.$this->suffix, 'member' => true, 'hasActiveSprint' => false],
            ['id' => $otherA->getId(), 'name' => 'A other '.$this->suffix, 'member' => false, 'hasActiveSprint' => false],
            ['id' => $archivedOther->getId(), 'name' => 'C archived '.$this->suffix, 'member' => false, 'hasActiveSprint' => false],
        ], $options);

        $this->client->request('GET', '/api/sprints/team-options?includeArchived=0');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['D member '.$this->suffix, 'A other '.$this->suffix], array_column($this->ownOptions(), 'name'));
    }

    public function testANonBooleanIncludeArchivedIsRejected(): void
    {
        $this->loginAsAlice();

        $this->client->request('GET', '/api/sprints/team-options?includeArchived=foo');

        self::assertResponseStatusCodeSame(422);
    }

    public function testTheBacklogSelectedTeamIsNotPreSelected(): void
    {
        $this->persistTeam('A member', member: true);
        $selected = $this->persistTeam('B other');
        $this->loginAsAlice();
        $this->client->jsonRequest('PUT', '/api/me/selected-team', ['teamId' => $selected->getId()]);
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/api/sprints/team-options');

        self::assertResponseStatusCodeSame(200);
        $body = $this->responseJson();
        self::assertTrue(array_is_list($body));
        foreach ($body as $option) {
            self::assertSame(['id', 'name', 'member', 'hasActiveSprint'], array_keys($option));
        }
        self::assertSame(['A member '.$this->suffix, 'B other '.$this->suffix], array_column($this->ownOptions(), 'name'));
    }

    // ---------------------------------------------------------------- helpers

    private function persistTeam(string $name, bool $member = false, bool $activeSprint = false, bool $archived = false): Team
    {
        $em = $this->entityManager();
        $team = new Team($name.' '.$this->suffix);
        if ($member) {
            $alice = $em->find(Developer::class, $this->alice->getId());
            self::assertNotNull($alice);
            $team->addMember($alice);
        }
        $em->persist($team);
        if ($activeSprint || $archived) {
            $sprint = new Sprint($team, 1, 'Sprint 1');
            if ($archived) {
                if (!$activeSprint) {
                    $sprint->close();
                }
                $team->archive();
            }
            $em->persist($sprint);
        }
        $em->flush();

        return $team;
    }

    private function loginAsAlice(): void
    {
        $this->client->jsonRequest('POST', '/api/login', ['email' => 'alice@example.com', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * The options of the teams created by this test, in the returned order.
     *
     * @return list<array<string, mixed>>
     */
    private function ownOptions(): array
    {
        return array_values(array_filter(
            $this->responseJson(),
            fn (array $option): bool => str_ends_with($option['name'], ' '.$this->suffix),
        ));
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return array<mixed>
     */
    private function responseJson(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
