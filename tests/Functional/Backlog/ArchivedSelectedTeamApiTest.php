<?php

namespace App\Tests\Functional\Backlog;

use App\Entity\Developer;
use App\Entity\Sprint;
use App\Entity\Team;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 126: an archived team is never the selected team.
 *
 * - Archiving a team (POST /api/teams/{id}/archive) clears it from every developer's preference:
 *   GET /api/me/preferences then answers {"selectedTeamId": null} and developer.selected_team_id
 *   is reset. Reactivating the team does not restore the old selection. Other selections are
 *   untouched, and a refused archiving (409) changes nothing.
 * - On reading, a preference pointing to an archived team (archived without going through the
 *   archiving service) is read as "no team selected".
 * - PUT /api/me/selected-team with an archived team: 422 {"error"}, the previous selection is kept.
 */
final class ArchivedSelectedTeamApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;
    private Developer $alice;
    private Developer $bob;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->register('alice@example.com', 'Alice');
        $this->bob = $this->register('bob@example.com', 'Bob');
    }

    // ---------------------------------------------------------------- archiving

    public function testArchivingTheSelectedTeamClearsThePreference(): void
    {
        $team = $this->newTeam(withSprint: true);
        $this->loginAs('bob@example.com');
        $this->select($team, $this->bob);

        $this->client->request('POST', '/api/teams/'.$team->getId().'/archive');
        self::assertResponseStatusCodeSame(200);

        $this->client->request('GET', '/api/me/preferences');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['selectedTeamId' => null], $this->responseJson());
        self::assertNull($this->storedSelection($this->bob));
    }

    public function testArchivingClearsThePreferenceOfEveryDeveloperWhoSelectedTheTeam(): void
    {
        $team = $this->newTeam(withSprint: true);
        $this->loginAs('alice@example.com');
        $this->select($team, $this->alice);

        $this->loginAs('bob@example.com');
        $this->client->request('POST', '/api/teams/'.$team->getId().'/archive');
        self::assertResponseStatusCodeSame(200);

        $this->loginAs('alice@example.com');
        $this->client->request('GET', '/api/me/preferences');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['selectedTeamId' => null], $this->responseJson());
        self::assertNull($this->storedSelection($this->alice));
    }

    public function testReactivatingTheTeamDoesNotRestoreTheSelection(): void
    {
        $team = $this->newTeam(withSprint: true);
        $this->loginAs('bob@example.com');
        $this->select($team, $this->bob);
        $this->client->request('POST', '/api/teams/'.$team->getId().'/archive');
        self::assertResponseStatusCodeSame(200);
        $this->client->request('GET', '/api/me/preferences');
        self::assertSame(['selectedTeamId' => null], $this->responseJson());

        $this->client->request('POST', '/api/teams/'.$team->getId().'/reactivate');
        self::assertResponseStatusCodeSame(200);

        $this->client->request('GET', '/api/me/preferences');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['selectedTeamId' => null], $this->responseJson());
        self::assertNull($this->storedSelection($this->bob));
    }

    public function testArchivingAnotherTeamKeepsTheSelection(): void
    {
        $selected = $this->newTeam(withSprint: true);
        $other = $this->newTeam(withSprint: true);
        $this->loginAs('bob@example.com');
        $this->select($selected, $this->bob);

        $this->client->request('POST', '/api/teams/'.$other->getId().'/archive');
        self::assertResponseStatusCodeSame(200);

        $this->client->request('GET', '/api/me/preferences');
        self::assertSame(['selectedTeamId' => $selected->getId()], $this->responseJson());
        self::assertSame($selected->getId(), $this->storedSelection($this->bob));
    }

    public function testARefusedArchivingKeepsTheSelection(): void
    {
        $team = $this->newTeam(withSprint: false);
        $this->loginAs('bob@example.com');
        $this->select($team, $this->bob);

        $this->client->request('POST', '/api/teams/'.$team->getId().'/archive');
        self::assertResponseStatusCodeSame(409);

        $this->client->request('GET', '/api/me/preferences');
        self::assertSame(['selectedTeamId' => $team->getId()], $this->responseJson());
        self::assertSame($team->getId(), $this->storedSelection($this->bob));
    }

    // ---------------------------------------------------------------- reading

    public function testAPreferencePointingToAnArchivedTeamIsReadAsNoSelection(): void
    {
        // Archived without the archiving service (legacy data, or archived before TASK 126).
        $team = $this->newTeam(withSprint: true, archived: true);
        $this->connection()->executeStatement(
            'UPDATE developer SET selected_team_id = ? WHERE id = ?',
            [$team->getId(), $this->bob->getId()],
        );
        $this->loginAs('bob@example.com');

        $this->client->request('GET', '/api/me/preferences');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['selectedTeamId' => null], $this->responseJson());
    }

    // ---------------------------------------------------------------- selection

    public function testSelectingAnArchivedTeamReturns422AndKeepsThePreviousSelection(): void
    {
        $active = $this->newTeam(withSprint: false);
        $archived = $this->newTeam(withSprint: true, archived: true);
        $this->loginAs('bob@example.com');
        $this->select($active, $this->bob);

        $this->client->jsonRequest('PUT', '/api/me/selected-team', ['teamId' => $archived->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame($active->getId(), $this->storedSelection($this->bob));

        $this->client->request('GET', '/api/me/preferences');
        self::assertSame(['selectedTeamId' => $active->getId()], $this->responseJson());
    }

    public function testSelectingAnArchivedTeamWithoutPreviousSelectionReturns422(): void
    {
        $archived = $this->newTeam(withSprint: true, archived: true);
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('PUT', '/api/me/selected-team', ['teamId' => $archived->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertNull($this->storedSelection($this->bob));
    }

    // ---------------------------------------------------------------- helpers

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, self::PASSWORD);
    }

    private function loginAs(string $email): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->jsonRequest('POST', '/api/login', ['email' => $email, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * Selects the team as the logged-in developer (passed to check the stored value).
     */
    private function select(Team $team, Developer $loggedIn): void
    {
        $this->client->jsonRequest('PUT', '/api/me/selected-team', ['teamId' => $team->getId()]);
        self::assertResponseStatusCodeSame(204);
        self::assertSame($team->getId(), $this->storedSelection($loggedIn));
    }

    private function newTeam(bool $withSprint, bool $archived = false): Team
    {
        $em = $this->entityManager();
        $team = new Team('Archived selection '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $em->persist($team);
        if ($withSprint) {
            $sprint = new Sprint($team, 1, 'Sprint 1');
            $sprint->close();
            $em->persist($sprint);
        }
        if ($archived) {
            $team->archive();
        }
        $em->flush();

        return $team;
    }

    /**
     * The selected team id stored on the developer, read from the database.
     */
    private function storedSelection(Developer $developer): ?int
    {
        $value = $this->connection()->fetchOne('SELECT selected_team_id FROM developer WHERE id = ?', [$developer->getId()]);

        return null === $value || false === $value ? null : (int) $value;
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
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
