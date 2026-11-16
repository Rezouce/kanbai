<?php

namespace App\Tests\Functional\ProjectManagement;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 020: project management API. Any authenticated developer may do everything;
 * anonymous calls get the JSON 401 of the firewall. Unknown ids: 404 {"error"}.
 *
 * Project JSON: {"id": int, "name": string, "url": string|null, "archived": bool}.
 *
 * - GET    /api/projects                      -> 200, active projects, ordered by name.
 * - GET    /api/projects?includeArchived=1    -> 200, all projects, ordered by name.
 * - GET    /api/projects?q=alp                -> 200, autocomplete: ACTIVE projects whose name
 *                                                contains q (trimmed) case-insensitively, ordered
 *                                                by name, at most 20. Blank q = no filter.
 * - GET    /api/projects?q=alp&includeArchived=1 -> 200, same search with the archived
 *                                                projects too, marked "archived": true (TASK 167).
 * - GET    /api/projects/{id}                 -> 200 (archived projects too: histories).
 * - POST   /api/projects {"name", "url"?}     -> 201 (trimmed name and url; missing/empty/blank
 *                                                url -> null); 422 blank/missing/too long name
 *                                                or invalid url (not an absolute http(s) URL;
 *                                                intranet hosts without TLD accepted, TASK 083);
 *                                                409 {"error"} name already used.
 * - PATCH  /api/projects/{id} {"name"?, "url"?} -> 200; absent field = unchanged, "url": null
 *                                                or "" clears it; archived projects too (stay
 *                                                archived, "archived" field ignored); 422 as
 *                                                above (nothing changed); 409 {"error"} name
 *                                                used by another project.
 * - DELETE /api/projects/{id}                 -> 204 when no task (archived ones included)
 *                                                references it; 409 {"error"} otherwise.
 * - POST   /api/projects/{id}/archive         -> 200 (archived: true), with or without tasks,
 *                                                idempotent, tasks keep their project.
 * - POST   /api/projects/{id}/reactivate      -> 200 (archived: false), idempotent.
 *
 * Names are unique case-insensitively after trim, archived projects included.
 */
final class ProjectApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    // ---------------------------------------------------------------- authentication

    /**
     * @param array<string, mixed>|null $payload
     */
    #[DataProvider('routes')]
    public function testAnonymousCallsAreRejected(string $method, string $path, ?array $payload): void
    {
        $project = $this->persistProject('Kanbai', 'https://kanbai.example.com');
        $url = str_replace('{id}', (string) $project->getId(), $path);

        if (null === $payload) {
            $this->client->request($method, $url);
        } else {
            $this->client->jsonRequest($method, $url, $payload);
        }

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());

        $reloaded = $this->findProject($project->getId());
        self::assertNotNull($reloaded);
        self::assertSame('Kanbai', $reloaded->getName());
        self::assertSame('https://kanbai.example.com', $reloaded->getUrl());
        self::assertFalse($reloaded->isArchived());
        self::assertSame(1, $this->countProjects());
    }

    /**
     * @return iterable<string, array{string, string, ?array<string, mixed>}>
     */
    public static function routes(): iterable
    {
        yield 'list' => ['GET', '/api/projects', null];
        yield 'list with archived' => ['GET', '/api/projects?includeArchived=1', null];
        yield 'search' => ['GET', '/api/projects?q=kan', null];
        yield 'show' => ['GET', '/api/projects/{id}', null];
        yield 'create' => ['POST', '/api/projects', ['name' => 'Website']];
        yield 'update' => ['PATCH', '/api/projects/{id}', ['name' => 'Website', 'url' => null]];
        yield 'delete' => ['DELETE', '/api/projects/{id}', null];
        yield 'archive' => ['POST', '/api/projects/{id}/archive', null];
        yield 'reactivate' => ['POST', '/api/projects/{id}/reactivate', null];
    }

    // ---------------------------------------------------------------- list / show

    public function testListReturnsActiveProjectsOrderedByName(): void
    {
        $charlie = $this->persistProject('Charlie', 'https://charlie.example.com');
        $alpha = $this->persistProject('Alpha');
        $this->persistArchivedProject('Bravo');
        $this->loginAsAnyDeveloper();

        $this->client->request('GET', '/api/projects');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([
            ['id' => $alpha->getId(), 'name' => 'Alpha', 'url' => null, 'archived' => false],
            ['id' => $charlie->getId(), 'name' => 'Charlie', 'url' => 'https://charlie.example.com', 'archived' => false],
        ], $this->responseJson());
    }

    public function testListWithArchivedReturnsAllProjectsOrderedByName(): void
    {
        $charlie = $this->persistProject('Charlie');
        $alpha = $this->persistProject('Alpha');
        $bravo = $this->persistArchivedProject('Bravo');
        $this->loginAsAnyDeveloper();

        $this->client->request('GET', '/api/projects?includeArchived=1');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            ['id' => $alpha->getId(), 'name' => 'Alpha', 'url' => null, 'archived' => false],
            ['id' => $bravo->getId(), 'name' => 'Bravo', 'url' => null, 'archived' => true],
            ['id' => $charlie->getId(), 'name' => 'Charlie', 'url' => null, 'archived' => false],
        ], $this->responseJson());
    }

    public function testListIsEmptyWhenThereIsNoProject(): void
    {
        $this->loginAsAnyDeveloper();

        $this->client->request('GET', '/api/projects');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->responseJson());
    }

    public function testSearchProposesActiveProjectsContainingTheQueryCaseInsensitively(): void
    {
        $this->persistProject('Website');
        $mobile = $this->persistProject('Alpine Mobile');
        $old = $this->persistProject('Old alpha');
        $alpha = $this->persistProject('ALPHA');
        $this->persistArchivedProject('Alpha legacy');
        $this->loginAsAnyDeveloper();

        $expected = [
            ['id' => $alpha->getId(), 'name' => 'ALPHA', 'url' => null, 'archived' => false],
            ['id' => $mobile->getId(), 'name' => 'Alpine Mobile', 'url' => null, 'archived' => false],
            ['id' => $old->getId(), 'name' => 'Old alpha', 'url' => null, 'archived' => false],
        ];

        $this->client->request('GET', '/api/projects?q=alp');
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame($expected, $this->responseJson());

        $this->client->request('GET', '/api/projects?q=legacy');
        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->responseJson());
    }

    /**
     * TASK 167: ?q= with includeArchived=1 also returns the matching archived projects, marked
     * "archived": true, so that the autocomplete can say "archived, reactivate it" instead of
     * announcing a new project. Same filter, order and limit as the plain search.
     */
    public function testSearchWithIncludeArchivedReturnsTheMatchingArchivedProjectsMarkedAsSuch(): void
    {
        $this->persistProject('Website');
        $mobile = $this->persistProject('Alpine Mobile');
        $alpha = $this->persistProject('ALPHA');
        $legacy = $this->persistArchivedProject('Alpha legacy');
        $this->persistArchivedProject('Beta legacy');
        $this->loginAsAnyDeveloper();

        $this->client->request('GET', '/api/projects?q=ALP&includeArchived=1');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            ['id' => $alpha->getId(), 'name' => 'ALPHA', 'url' => null, 'archived' => false],
            ['id' => $legacy->getId(), 'name' => 'Alpha legacy', 'url' => null, 'archived' => true],
            ['id' => $mobile->getId(), 'name' => 'Alpine Mobile', 'url' => null, 'archived' => false],
        ], $this->responseJson());

        // Exact name of an archived project.
        $this->client->request('GET', '/api/projects?q='.rawurlencode(' alpha LEGACY ').'&includeArchived=1');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            [['id' => $legacy->getId(), 'name' => 'Alpha legacy', 'url' => null, 'archived' => true]],
            $this->responseJson(),
        );

        // Without includeArchived, the archived project stays hidden.
        $this->client->request('GET', '/api/projects?q=alpha%20legacy');
        self::assertSame([], $this->responseJson());
    }

    public function testSearchTakesWildcardsLiterally(): void
    {
        $this->persistProject('Alpha');
        $percent = $this->persistProject('100% done');
        $this->loginAsAnyDeveloper();

        $this->client->request('GET', '/api/projects?q='.rawurlencode('%'));

        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            ['id' => $percent->getId(), 'name' => '100% done', 'url' => null, 'archived' => false],
        ], $this->responseJson());
    }

    public function testSearchReturnsAtMostTwentyProjects(): void
    {
        for ($i = 25; $i >= 1; --$i) {
            $this->persistProject(\sprintf('Project %02d', $i));
        }
        $this->loginAsAnyDeveloper();

        $this->client->request('GET', '/api/projects?q=project');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            array_map(static fn (int $i): string => \sprintf('Project %02d', $i), range(1, 20)),
            array_column($this->responseJson(), 'name'),
        );
    }

    public function testABlankQueryListsActiveProjects(): void
    {
        $this->persistProject('Beta');
        $this->persistProject('Alpha');
        $this->persistArchivedProject('Archived');
        $this->loginAsAnyDeveloper();

        $this->client->request('GET', '/api/projects?q=');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['Alpha', 'Beta'], array_column($this->responseJson(), 'name'));
    }

    public function testShowReturnsAProject(): void
    {
        $project = $this->persistProject('Kanbai', 'https://kanbai.example.com');
        $this->loginAsAnyDeveloper();

        $this->client->request('GET', '/api/projects/'.$project->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(
            ['id' => $project->getId(), 'name' => 'Kanbai', 'url' => 'https://kanbai.example.com', 'archived' => false],
            $this->responseJson(),
        );
    }

    public function testShowReturnsAnArchivedProject(): void
    {
        $project = $this->persistArchivedProject('Legacy');
        $this->loginAsAnyDeveloper();

        $this->client->request('GET', '/api/projects/'.$project->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['id' => $project->getId(), 'name' => 'Legacy', 'url' => null, 'archived' => true], $this->responseJson());
    }

    public function testUnknownProjectIsNotFound(): void
    {
        $this->loginAsAnyDeveloper();

        foreach ([
            ['GET', '', null],
            ['PATCH', '', ['name' => 'Website']],
            ['DELETE', '', null],
            ['POST', '/archive', null],
            ['POST', '/reactivate', null],
        ] as [$method, $suffix, $payload]) {
            $url = '/api/projects/999999999'.$suffix;
            if (null === $payload) {
                $this->client->request($method, $url);
            } else {
                $this->client->jsonRequest($method, $url, $payload);
            }

            self::assertResponseStatusCodeSame(404, $method.' '.$url);
            self::assertArrayHasKey('error', $this->responseJson(), $method.' '.$url);
        }
    }

    // ---------------------------------------------------------------- create

    public function testAnyDeveloperCreatesAProject(): void
    {
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('POST', '/api/projects', ['name' => '  Kanbai  ', 'url' => '  https://kanbai.example.com  ']);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->responseJson();
        self::assertIsInt($json['id']);
        self::assertSame(['id' => $json['id'], 'name' => 'Kanbai', 'url' => 'https://kanbai.example.com', 'archived' => false], $json);

        $project = $this->findProject($json['id']);
        self::assertNotNull($project);
        self::assertSame('Kanbai', $project->getName());
        self::assertSame('https://kanbai.example.com', $project->getUrl());
        self::assertFalse($project->isArchived());
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('payloadsWithoutUrl')]
    public function testAProjectCreatedWithoutUrlHasANullUrl(array $payload): void
    {
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('POST', '/api/projects', $payload);

        self::assertResponseStatusCodeSame(201);
        $json = $this->responseJson();
        self::assertSame(['id' => $json['id'], 'name' => 'Kanbai', 'url' => null, 'archived' => false], $json);
        self::assertNull($this->findProject($json['id'])?->getUrl());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function payloadsWithoutUrl(): iterable
    {
        yield 'missing' => [['name' => 'Kanbai']];
        yield 'null' => [['name' => 'Kanbai', 'url' => null]];
        yield 'empty' => [['name' => 'Kanbai', 'url' => '']];
        yield 'blank' => [['name' => 'Kanbai', 'url' => '   ']];
    }

    public function testCreationIgnoresTheArchivedField(): void
    {
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('POST', '/api/projects', ['name' => 'Kanbai', 'archived' => true]);

        self::assertResponseStatusCodeSame(201);
        self::assertFalse($this->responseJson()['archived']);
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidCreationPayloads')]
    public function testCreationWithAnInvalidPayloadIsRejected(array $payload): void
    {
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('POST', '/api/projects', $payload);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->countProjects());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidCreationPayloads(): iterable
    {
        yield 'empty name' => [['name' => '']];
        yield 'whitespace name' => [['name' => '   ']];
        yield 'missing name' => [['url' => 'https://kanbai.example.com']];
        yield 'too long name' => [['name' => str_repeat('a', 256)]];
        yield 'not a url' => [['name' => 'Kanbai', 'url' => 'not a url']];
        yield 'url without scheme' => [['name' => 'Kanbai', 'url' => 'kanbai.example.com']];
        yield 'javascript url' => [['name' => 'Kanbai', 'url' => 'javascript:alert(1)']];
    }

    #[DataProvider('usedNames')]
    public function testCreatingAProjectWithAUsedNameIsAConflict(string $name, bool $existingIsArchived): void
    {
        $existing = $existingIsArchived ? $this->persistArchivedProject('Alpha') : $this->persistProject('Alpha');
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('POST', '/api/projects', ['name' => $name]);

        $this->assertConflict();
        self::assertSame(1, $this->countProjects());
        self::assertSame('Alpha', $this->findProject($existing->getId())?->getName());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function usedNames(): iterable
    {
        yield 'same name' => ['Alpha', false];
        yield 'other case and spaces' => ['  aLPHA ', false];
        yield 'name of an archived project' => ['alpha', true];
    }

    // ---------------------------------------------------------------- update

    public function testAnyDeveloperRenamesAProjectAndChangesItsUrl(): void
    {
        $project = $this->persistProject('Kanbai', 'https://first.example.com');
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('PATCH', '/api/projects/'.$project->getId(), [
            'name' => '  Kanbai v2  ',
            'url' => '  https://second.example.com  ',
        ]);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(
            ['id' => $project->getId(), 'name' => 'Kanbai v2', 'url' => 'https://second.example.com', 'archived' => false],
            $this->responseJson(),
        );
        $reloaded = $this->findProject($project->getId());
        self::assertSame('Kanbai v2', $reloaded?->getName());
        self::assertSame('https://second.example.com', $reloaded?->getUrl());
    }

    public function testRenamingKeepsTheUrlWhenItIsAbsent(): void
    {
        $project = $this->persistProject('Kanbai', 'https://kanbai.example.com');
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('PATCH', '/api/projects/'.$project->getId(), ['name' => 'Kanbai v2']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            ['id' => $project->getId(), 'name' => 'Kanbai v2', 'url' => 'https://kanbai.example.com', 'archived' => false],
            $this->responseJson(),
        );
        self::assertSame('https://kanbai.example.com', $this->findProject($project->getId())?->getUrl());
    }

    public function testChangingTheUrlKeepsTheNameWhenItIsAbsent(): void
    {
        $project = $this->persistProject('Kanbai', 'https://first.example.com');
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('PATCH', '/api/projects/'.$project->getId(), ['url' => 'https://second.example.com']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            ['id' => $project->getId(), 'name' => 'Kanbai', 'url' => 'https://second.example.com', 'archived' => false],
            $this->responseJson(),
        );
        $reloaded = $this->findProject($project->getId());
        self::assertSame('Kanbai', $reloaded?->getName());
        self::assertSame('https://second.example.com', $reloaded?->getUrl());
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('clearingUrls')]
    public function testTheUrlCanBeCleared(array $payload): void
    {
        $project = $this->persistProject('Kanbai', 'https://kanbai.example.com');
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('PATCH', '/api/projects/'.$project->getId(), $payload);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['id' => $project->getId(), 'name' => 'Kanbai', 'url' => null, 'archived' => false], $this->responseJson());
        self::assertNull($this->findProject($project->getId())?->getUrl());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function clearingUrls(): iterable
    {
        yield 'null' => [['url' => null]];
        yield 'empty' => [['url' => '']];
    }

    public function testAnArchivedProjectCanBeUpdatedAndStaysArchived(): void
    {
        $project = $this->persistArchivedProject('Legacy');
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('PATCH', '/api/projects/'.$project->getId(), [
            'name' => 'Old Kanbai',
            'url' => 'https://old.example.com',
            'archived' => false,
        ]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            ['id' => $project->getId(), 'name' => 'Old Kanbai', 'url' => 'https://old.example.com', 'archived' => true],
            $this->responseJson(),
        );
        self::assertTrue($this->findProject($project->getId())?->isArchived());
    }

    public function testAProjectCanBeRenamedToADifferentCaseOfItsOwnName(): void
    {
        $project = $this->persistProject('Kanbai');
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('PATCH', '/api/projects/'.$project->getId(), ['name' => 'KANBAI']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('KANBAI', $this->findProject($project->getId())?->getName());
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidUpdatePayloads')]
    public function testUpdateWithAnInvalidPayloadIsRejectedAndChangesNothing(array $payload): void
    {
        $project = $this->persistProject('Kanbai', 'https://kanbai.example.com');
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('PATCH', '/api/projects/'.$project->getId(), $payload);

        self::assertResponseStatusCodeSame(422);
        $reloaded = $this->findProject($project->getId());
        self::assertSame('Kanbai', $reloaded?->getName());
        self::assertSame('https://kanbai.example.com', $reloaded?->getUrl());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidUpdatePayloads(): iterable
    {
        yield 'empty name' => [['name' => '']];
        yield 'whitespace name' => [['name' => '   ']];
        yield 'too long name' => [['name' => str_repeat('a', 256)]];
        yield 'not a url' => [['url' => 'not a url']];
        yield 'javascript url' => [['url' => 'javascript:alert(1)']];
        yield 'valid name with invalid url' => [['name' => 'Kanbai v2', 'url' => 'not a url']];
        yield 'invalid name with valid url' => [['name' => '  ', 'url' => 'https://other.example.com']];
    }

    public function testRenamingToTheNameOfAnotherProjectIsAConflict(): void
    {
        $this->persistArchivedProject('Alpha');
        $project = $this->persistProject('Beta', 'https://beta.example.com');
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('PATCH', '/api/projects/'.$project->getId(), ['name' => ' ALPHA ', 'url' => 'https://other.example.com']);

        $this->assertConflict();
        $reloaded = $this->findProject($project->getId());
        self::assertSame('Beta', $reloaded?->getName());
        self::assertSame('https://beta.example.com', $reloaded?->getUrl());
    }

    // ---------------------------------------------------------------- delete

    public function testAProjectWithoutTaskIsDeleted(): void
    {
        $project = $this->persistProject('Kanbai');
        $this->loginAsAnyDeveloper();
        $id = $project->getId();

        $this->client->request('DELETE', '/api/projects/'.$id);

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', (string) $this->client->getResponse()->getContent());
        self::assertNull($this->findProject($id));

        $this->client->request('GET', '/api/projects/'.$id);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAProjectWithTasksCannotBeDeleted(): void
    {
        $project = $this->persistProject('Kanbai');
        $this->persistTask($project);
        $this->loginAsAnyDeveloper();

        $this->client->request('DELETE', '/api/projects/'.$project->getId());

        $this->assertConflict();
        self::assertNotNull($this->findProject($project->getId()));
        self::assertSame(1, $this->countTasks($project->getId()));
    }

    public function testAProjectWithOnlyArchivedTasksCannotBeDeleted(): void
    {
        $project = $this->persistProject('Kanbai');
        $task = $this->persistTask($project);
        $task->archive();
        $this->entityManager()->flush();
        $this->loginAsAnyDeveloper();

        $this->client->request('DELETE', '/api/projects/'.$project->getId());

        $this->assertConflict();
        self::assertNotNull($this->findProject($project->getId()));
    }

    // ---------------------------------------------------------------- archive / reactivate

    public function testAProjectWithTasksIsArchivedAndItsTasksKeepIt(): void
    {
        $project = $this->persistProject('Kanbai', 'https://kanbai.example.com');
        $this->persistTask($project);
        $this->loginAsAnyDeveloper();

        $this->client->request('POST', '/api/projects/'.$project->getId().'/archive');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(
            ['id' => $project->getId(), 'name' => 'Kanbai', 'url' => 'https://kanbai.example.com', 'archived' => true],
            $this->responseJson(),
        );
        self::assertTrue($this->findProject($project->getId())?->isArchived());
        self::assertSame(1, $this->countTasks($project->getId()));

        // No longer proposed, still visible.
        $this->client->request('GET', '/api/projects?q=kan');
        self::assertSame([], $this->responseJson());
        $this->client->request('GET', '/api/projects');
        self::assertSame([], $this->responseJson());
        $this->client->request('GET', '/api/projects/'.$project->getId());
        self::assertResponseStatusCodeSame(200);
    }

    public function testAProjectWithoutTaskIsArchived(): void
    {
        $project = $this->persistProject('Kanbai');
        $this->loginAsAnyDeveloper();

        $this->client->request('POST', '/api/projects/'.$project->getId().'/archive');

        self::assertResponseStatusCodeSame(200);
        self::assertTrue($this->responseJson()['archived']);
        self::assertTrue($this->findProject($project->getId())?->isArchived());
    }

    public function testArchivingIsIdempotent(): void
    {
        $project = $this->persistArchivedProject('Legacy');
        $this->loginAsAnyDeveloper();

        $this->client->request('POST', '/api/projects/'.$project->getId().'/archive');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['id' => $project->getId(), 'name' => 'Legacy', 'url' => null, 'archived' => true], $this->responseJson());
    }

    public function testAnyDeveloperReactivatesAProject(): void
    {
        $project = $this->persistArchivedProject('Legacy');
        $this->persistTask($project);
        $this->loginAsAnyDeveloper();

        $this->client->request('POST', '/api/projects/'.$project->getId().'/reactivate');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['id' => $project->getId(), 'name' => 'Legacy', 'url' => null, 'archived' => false], $this->responseJson());
        self::assertFalse($this->findProject($project->getId())?->isArchived());
        self::assertSame(1, $this->countTasks($project->getId()));

        $this->client->request('GET', '/api/projects?q=leg');
        self::assertSame([['id' => $project->getId(), 'name' => 'Legacy', 'url' => null, 'archived' => false]], $this->responseJson());
    }

    public function testReactivationIsIdempotent(): void
    {
        $project = $this->persistProject('Kanbai');
        $this->loginAsAnyDeveloper();

        $this->client->request('POST', '/api/projects/'.$project->getId().'/reactivate');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['id' => $project->getId(), 'name' => 'Kanbai', 'url' => null, 'archived' => false], $this->responseJson());
    }

    // ---------------------------------------------------------------- helpers

    private function assertConflict(): void
    {
        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $error = $this->responseJson()['error'] ?? null;
        self::assertIsString($error);
        self::assertNotSame('', trim($error));
    }

    private function loginAsAnyDeveloper(): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);
        $developer = $registration->register('alice@example.com', 'Alice', self::PASSWORD);

        $this->client->jsonRequest('POST', '/api/login', ['email' => 'alice@example.com', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);

        return $developer;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function persistProject(string $name, ?string $url = null): Project
    {
        $project = new Project($name, $url);
        $this->entityManager()->persist($project);
        $this->entityManager()->flush();

        return $project;
    }

    private function persistArchivedProject(string $name): Project
    {
        $project = $this->persistProject($name);
        $project->archive();
        $this->entityManager()->flush();

        return $project;
    }

    private function persistTask(Project $project): Task
    {
        $creator = new Developer(\sprintf('creator-%s@example.com', bin2hex(random_bytes(4))), 'Creator');
        $creator->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $team = new Team('Project API team');
        $type = new TaskType('Project API type');
        $task = new Task('A task', $project, $team, $type, $creator);
        foreach ([$creator, $team, $type, $task] as $entity) {
            $this->entityManager()->persist($entity);
        }
        $this->entityManager()->flush();

        return $task;
    }

    private function findProject(?int $id): ?Project
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();

        return $entityManager->find(Project::class, $id);
    }

    private function countProjects(): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM project');
    }

    private function countTasks(?int $projectId): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM task WHERE project_id = ?',
            [$projectId],
        );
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
