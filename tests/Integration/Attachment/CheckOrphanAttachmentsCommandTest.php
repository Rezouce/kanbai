<?php

namespace App\Tests\Integration\Attachment;

use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Service\Attachment\AttachmentStorage;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * TASK 135: `app:attachments:check-orphans` compares the attachment storage directory
 * (parameter kanbai.storage_dir, "<storage dir>/<2 first key chars>/<key>") with the
 * attachment table.
 *
 * Contract:
 * - it lists the files without row (each identified by its storage key, e.g. its path relative
 *   to the storage directory) and the rows without file (each identified by its attachment id
 *   and its storage key);
 * - consistent attachments (row and file) are not listed;
 * - it is read-only: it deletes no file and no row;
 * - exit code Command::SUCCESS when nothing is found (also when the storage directory does not
 *   exist yet), Command::FAILURE when at least one anomaly is found (usable from a cron/monitor).
 */
final class CheckOrphanAttachmentsCommandTest extends KernelTestCase
{
    use TestStorageDirectoryTrait;

    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private AttachmentStorage $storage;
    private Task $task;
    private Developer $author;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->storage = self::getContainer()->get(AttachmentStorage::class);

        $this->author = new Developer('author@example.com', 'Author');
        $this->author->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $project = new Project('Kanbai');
        $team = new Team('Core');
        $type = new TaskType('Task 135 orphans type');
        $this->task = new Task('Fix the login page', $project, $team, $type, $this->author);
        foreach ([$this->author, $project, $team, $type, $this->task] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        self::wipeStorageDirectory();
    }

    protected function tearDown(): void
    {
        self::wipeStorageDirectory();
        parent::tearDown();
    }

    public function testListsFilesWithoutRowAndRowsWithoutFile(): void
    {
        $healthy = $this->storage->storeForTask($this->task, $this->author, 'healthy.txt', 'healthy');
        $comment = new Comment($this->task, $this->author, ['type' => 'doc', 'content' => []]);
        $this->entityManager->persist($comment);
        $this->entityManager->flush();
        $healthyComment = $this->storage->storeForComment($comment, $this->author, 'comment.png', 'comment');

        $orphanKey = self::newKey();
        $orphanPath = $this->writeOrphanFile($orphanKey, 'left behind');

        $missingKey = self::newKey();
        $missing = Attachment::forDod($this->task, $this->author, 'missing.pdf', 'application/pdf', 42, $missingKey);
        $this->entityManager->persist($missing);
        $this->entityManager->flush();
        self::assertFileDoesNotExist($this->storage->path($missing), 'Precondition: the row has no file.');

        $tester = $this->runCheck();
        $display = $tester->getDisplay();

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $display);
        self::assertStringContainsString($orphanKey, $display, 'the file without row is listed');
        self::assertStringContainsString($missingKey, $display, 'the row without file is listed');
        self::assertMatchesRegularExpression('/(?<!\d)'.$missing->getId().'(?!\d)/', $display, 'the row without file is identified by its id');
        self::assertStringNotContainsString($healthy->getStorageKey(), $display, 'a consistent attachment is not listed');
        self::assertStringNotContainsString($healthyComment->getStorageKey(), $display, 'a consistent attachment is not listed');

        // Read-only: nothing is deleted.
        self::assertFileExists($orphanPath);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM attachment WHERE id = ?', [$missing->getId()]));
        self::assertFileExists($this->storage->path($healthy));
        self::assertFileExists($this->storage->path($healthyComment));
    }

    public function testOnlyAFileWithoutRowIsReported(): void
    {
        $this->storage->storeForTask($this->task, $this->author, 'healthy.txt', 'healthy');
        $orphanKey = self::newKey();
        $this->writeOrphanFile($orphanKey, 'left behind');

        $tester = $this->runCheck();

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString($orphanKey, $tester->getDisplay());
    }

    public function testOnlyARowWithoutFileIsReported(): void
    {
        $this->storage->storeForTask($this->task, $this->author, 'healthy.txt', 'healthy');
        $missingKey = self::newKey();
        $this->entityManager->persist(Attachment::forTask($this->task, $this->author, 'missing.txt', 'text/plain', 1, $missingKey));
        $this->entityManager->flush();

        $tester = $this->runCheck();

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString($missingKey, $tester->getDisplay());
    }

    public function testSucceedsWhenRowsAndFilesMatch(): void
    {
        $healthy = $this->storage->storeForTask($this->task, $this->author, 'healthy.txt', 'healthy');

        $tester = $this->runCheck();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringNotContainsString($healthy->getStorageKey(), $tester->getDisplay());
        self::assertFileExists($this->storage->path($healthy));
    }

    public function testSucceedsWhenTheStorageDirectoryDoesNotExistAndThereIsNoAttachment(): void
    {
        self::assertDirectoryDoesNotExist(self::storageDirectory(), 'Precondition: no storage directory.');

        $tester = $this->runCheck();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    private function runCheck(): CommandTester
    {
        $application = new Application(self::$kernel);
        $tester = new CommandTester($application->find('app:attachments:check-orphans'));
        $tester->execute([], ['interactive' => false]);

        return $tester;
    }

    /**
     * A storage key of the same shape as the ones AttachmentStorage generates.
     */
    private static function newKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Writes a file at the place AttachmentStorage would store the given key, without any row.
     */
    private function writeOrphanFile(string $key, string $content): string
    {
        $path = rtrim(self::storageDirectory(), '/\\').\DIRECTORY_SEPARATOR.substr($key, 0, 2).\DIRECTORY_SEPARATOR.$key;
        new Filesystem()->dumpFile($path, $content);

        return $path;
    }
}
