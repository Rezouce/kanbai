<?php

namespace App\Tests\Functional\Backlog;

use App\Entity\Developer;
use App\Entity\Team;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 035: the team selected by a developer, kept across logins.
 *
 * - PUT /api/me/selected-team, body {"teamId": int|null}: 204 without body; stored on the
 *   developer (developer.selected_team_id, nullable). null clears the selection.
 * - GET /api/me/preferences: 200 {"selectedTeamId": int|null}. No team selected by default.
 * - Unknown team: 404. Invalid payload (teamId missing, not an integer or null): 422; in both
 *   cases the previous selection is kept.
 * - The selection is per developer and survives a new login.
 * - Anonymous: 401 on both routes.
 */
final class SelectedTeamApiTest extends WebTestCase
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

    // ---------------------------------------------------------------- access

    public function testAnonymousCannotSelectATeam(): void
    {
        $team = $this->newTeam();

        $this->client->jsonRequest('PUT', '/api/me/selected-team', ['teamId' => $team->getId()]);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertNull($this->storedSelection($this->bob));
    }

    public function testAnonymousCannotReadThePreferences(): void
    {
        $this->client->request('GET', '/api/me/preferences');

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
    }

    // ---------------------------------------------------------------- selection

    public function testNoTeamIsSelectedByDefault(): void
    {
        $this->loginAs('bob@example.com');

        $this->client->request('GET', '/api/me/preferences');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['selectedTeamId' => null], $this->responseJson());
    }

    public function testTheSelectedTeamIsStoredOnTheDeveloper(): void
    {
        $team = $this->newTeam();
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('PUT', '/api/me/selected-team', ['teamId' => $team->getId()]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', (string) $this->client->getResponse()->getContent());
        self::assertSame($team->getId(), $this->storedSelection($this->bob));

        $this->client->request('GET', '/api/me/preferences');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['selectedTeamId' => $team->getId()], $this->responseJson());
    }

    public function testTheSelectionSurvivesTheNextLogin(): void
    {
        $team = $this->newTeam();
        $this->loginAs('bob@example.com');
        $this->client->jsonRequest('PUT', '/api/me/selected-team', ['teamId' => $team->getId()]);
        self::assertResponseStatusCodeSame(204);

        $this->loginAs('bob@example.com');

        $this->client->request('GET', '/api/me/preferences');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['selectedTeamId' => $team->getId()], $this->responseJson());
    }

    public function testTheSelectionIsPerDeveloper(): void
    {
        $team = $this->newTeam();
        $this->loginAs('alice@example.com');
        $this->client->jsonRequest('PUT', '/api/me/selected-team', ['teamId' => $team->getId()]);
        self::assertResponseStatusCodeSame(204);

        $this->loginAs('bob@example.com');

        $this->client->request('GET', '/api/me/preferences');
        self::assertSame(['selectedTeamId' => null], $this->responseJson());
    }

    public function testSelectingAnotherTeamReplacesThePreviousOne(): void
    {
        $first = $this->newTeam();
        $second = $this->newTeam();
        $this->loginAs('bob@example.com');
        $this->client->jsonRequest('PUT', '/api/me/selected-team', ['teamId' => $first->getId()]);
        self::assertResponseStatusCodeSame(204);
        $this->client->jsonRequest('PUT', '/api/me/selected-team', ['teamId' => $second->getId()]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame($second->getId(), $this->storedSelection($this->bob));
    }

    public function testClearingTheSelection(): void
    {
        $team = $this->newTeam();
        $this->loginAs('bob@example.com');
        $this->client->jsonRequest('PUT', '/api/me/selected-team', ['teamId' => $team->getId()]);
        self::assertResponseStatusCodeSame(204);

        $this->client->jsonRequest('PUT', '/api/me/selected-team', ['teamId' => null]);

        self::assertResponseStatusCodeSame(204);
        self::assertNull($this->storedSelection($this->bob));

        $this->client->request('GET', '/api/me/preferences');
        self::assertSame(['selectedTeamId' => null], $this->responseJson());
    }

    public function testSelectingAnUnknownTeamReturns404AndKeepsThePreviousSelection(): void
    {
        $team = $this->newTeam();
        $this->loginAs('bob@example.com');
        $this->client->jsonRequest('PUT', '/api/me/selected-team', ['teamId' => $team->getId()]);
        self::assertResponseStatusCodeSame(204);

        $this->client->jsonRequest('PUT', '/api/me/selected-team', ['teamId' => 999999999]);

        self::assertResponseStatusCodeSame(404);
        self::assertSame($team->getId(), $this->storedSelection($this->bob));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidPayloads(): iterable
    {
        yield 'teamId missing' => [['other' => 1]];
        yield 'teamId not an integer' => [['teamId' => 'abc']];
        yield 'teamId an array' => [['teamId' => []]];
    }

    #[DataProvider('invalidPayloads')]
    public function testAnInvalidPayloadIsRejectedAndChangesNothing(array $payload): void
    {
        $team = $this->newTeam();
        $this->loginAs('bob@example.com');
        $this->client->jsonRequest('PUT', '/api/me/selected-team', ['teamId' => $team->getId()]);
        self::assertResponseStatusCodeSame(204);

        $this->client->jsonRequest('PUT', '/api/me/selected-team', $payload);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($team->getId(), $this->storedSelection($this->bob));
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

    private function newTeam(): Team
    {
        $em = $this->entityManager();
        $team = new Team('Selection team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $em->persist($team);
        $em->flush();

        return $team;
    }

    /**
     * The selected team id stored on the developer, read from the database.
     */
    private function storedSelection(Developer $developer): ?int
    {
        $value = $this->connection()->fetchOne('SELECT selected_team_id FROM developer WHERE id = ?', [$developer->getId()]);

        return null === $value ? null : (int) $value;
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
