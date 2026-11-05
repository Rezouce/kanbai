<?php

namespace App\Tests\Functional\Confirmations;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 071: the anonymization confirmation before any file is added or replaced
 * (POST /api/tasks/{id}/attachments and POST /api/attachments/{id}/replace, Kanbai.md,
 * "confirmation d'anonymisation").
 *
 * Without the confirmation ("anonymized" = "1" or "true"), the file is refused with 422
 * {"error"} and nothing is stored or replaced.
 */
final class AttachmentAnonymizationConfirmationApiTest extends WebTestCase
{
    use ConfirmationFixtures;

    protected function setUp(): void
    {
        $this->bootConfirmationClient();
    }

    protected function tearDown(): void
    {
        $this->removeConfirmationTemporaryFiles();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function missingConfirmations(): iterable
    {
        yield 'absent' => [[]];
        yield 'empty' => [['anonymized' => '']];
        yield '0' => [['anonymized' => '0']];
        yield 'false' => [['anonymized' => 'false']];
    }

    /**
     * @param array<string, string> $parameters
     */
    #[DataProvider('missingConfirmations')]
    public function testAddingAFileWithoutTheConfirmationIsRefusedAndStoresNothing(array $parameters): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($team, $type, $alice, 3.0);
        $before = $this->snapshot($task);
        $this->loginAs('alice@example.com');

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/attachments', $parameters, ['file' => $this->upload('secret', 'secret.txt')]);

        self::assertResponseStatusCodeSame(422);
        self::assertIsString($this->responseJson()['error'] ?? null);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM attachment WHERE task_id = ?', (int) $task->getId()));
        self::assertSame($before, $this->snapshot($task));
    }

    /**
     * @param array<string, string> $parameters
     */
    #[DataProvider('missingConfirmations')]
    public function testReplacingAFileWithoutTheConfirmationIsRefusedAndKeepsTheStoredFile(array $parameters): void
    {
        [$team, $type] = $this->newTeam();
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($team, $type, $alice, 3.0);
        $this->loginAs('alice@example.com');
        $this->client->request('POST', '/api/tasks/'.$task->getId().'/attachments', ['anonymized' => '1'], ['file' => $this->upload('original', 'original.txt')]);
        self::assertResponseStatusCodeSame(201);
        $attachmentId = (int) $this->responseJson()['id'];
        $before = $this->snapshot($task);

        $this->client->request('POST', '/api/attachments/'.$attachmentId.'/replace', $parameters, ['file' => $this->upload('replacement', 'replacement.txt')]);

        self::assertResponseStatusCodeSame(422);
        self::assertIsString($this->responseJson()['error'] ?? null);
        self::assertSame($before, $this->snapshot($task), 'The stored attachment is untouched.');
    }
}
