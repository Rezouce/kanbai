<?php

namespace App\Tests\Functional\ProjectManagement;

use App\Entity\Project;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 083, point 4: project URLs may point to intranet hosts without a top-level domain
 * (e.g. http://gitlab/), as Kanbai is an internal tool. Decision: the Assert\Url constraint of
 * App\Entity\Project no longer requires a TLD. Everything else is unchanged: only http(s), an
 * absolute URL with a host, trimmed, blank = null (see ProjectApiTest).
 */
final class ProjectIntranetUrlApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    #[DataProvider('intranetUrls')]
    public function testAProjectIsCreatedWithAnIntranetUrl(string $url): void
    {
        $this->login();

        $this->client->jsonRequest('POST', '/api/projects', ['name' => 'Kanbai', 'url' => '  '.$url.'  ']);

        self::assertResponseStatusCodeSame(201);
        $body = $this->responseJson();
        self::assertSame($url, $body['url']);
        self::assertSame($url, $this->findProject((int) $body['id'])?->getUrl());
    }

    #[DataProvider('intranetUrls')]
    public function testTheUrlOfAProjectIsChangedToAnIntranetUrl(string $url): void
    {
        $project = $this->persistProject('Kanbai', 'https://kanbai.example.com');
        $this->login();

        $this->client->jsonRequest('PATCH', '/api/projects/'.$project->getId(), ['url' => $url]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($url, $this->responseJson()['url']);
        self::assertSame($url, $this->findProject($project->getId())?->getUrl());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function intranetUrls(): iterable
    {
        yield 'host only' => ['http://gitlab/'];
        yield 'host without trailing slash' => ['https://jira'];
        yield 'host with port and path' => ['http://gitlab:8080/team/kanbai'];
        yield 'host with path and query' => ['https://wiki/display/KAN?view=all'];
    }

    #[DataProvider('stillInvalidUrls')]
    public function testUrlsThatAreNotAbsoluteHttpUrlsAreStillRejected(string $url): void
    {
        $this->login();

        $this->client->jsonRequest('POST', '/api/projects', ['name' => 'Kanbai', 'url' => $url]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM project'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function stillInvalidUrls(): iterable
    {
        yield 'no scheme' => ['gitlab/team/kanbai'];
        yield 'ftp scheme' => ['ftp://gitlab/'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'text' => ['not a url'];
    }

    private function login(): void
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);
        $registration->register('alice@example.com', 'Alice', self::PASSWORD);

        $this->client->jsonRequest('POST', '/api/login', ['email' => 'alice@example.com', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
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

    private function findProject(?int $id): ?Project
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();

        return $entityManager->find(Project::class, $id);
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
