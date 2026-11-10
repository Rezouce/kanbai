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
use App\Service\Comment\CommentDeletion;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * TASK 135: a comment carrying attachments can only be deleted through
 * App\Service\Comment\CommentDeletion (which deletes the files after the commit), never by a
 * direct SQL DELETE or an ORM remove that would leave the files on disk without their rows.
 *
 * Contract:
 * - the foreign key attachment.comment_id -> comment.id is ON DELETE RESTRICT (it was CASCADE,
 *   migration 20261102113048); the ORM mapping declares the same, so doctrine:schema:validate
 *   passes; attachment.task_id stays ON DELETE CASCADE;
 * - a direct SQL DELETE of a comment with an attachment fails with SQLSTATE 23503
 *   (foreign_key_violation), and so does an ORM remove of the comment outside the service;
 *   nothing is deleted (comment, attachment row, file);
 * - a comment without attachment can still be deleted by SQL;
 * - deleting a task (database cascade, used by TaskDeletion) still deletes its comments and all
 *   its attachments, comment attachments included;
 * - CommentDeletion keeps working (see also App\Tests\Integration\Comment\CommentDeletionTest);
 * - a single Doctrine migration (in src/Migrations, recognisable by its
 *   "FOREIGN KEY (comment_id) REFERENCES comment (id) ON DELETE RESTRICT" SQL) makes the change;
 *   its down() restores ON DELETE CASCADE, its up() restores RESTRICT, data untouched.
 *
 * Statements expected to fail are run inside a nested DBAL transaction (a savepoint under
 * DAMA), so the test transaction stays usable afterwards.
 */
final class CommentAttachmentForeignKeyTest extends KernelTestCase
{
    use TestStorageDirectoryTrait;

    private const string FOREIGN_KEY_VIOLATION = '23503';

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
        $type = new TaskType('Task 135 type');
        $this->task = new Task('Fix the login page', $project, $team, $type, $this->author);
        foreach ([$this->author, $project, $team, $type, $this->task] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
    }

    protected function tearDown(): void
    {
        self::wipeStorageDirectory();
        parent::tearDown();
    }

    // ------------------------------------------------- direct deletion is refused

    public function testSqlDeleteOfACommentWithAnAttachmentFails(): void
    {
        $comment = $this->newComment('with a file');
        $attachment = $this->storage->storeForComment($comment, $this->author, 'logs.txt', 'some logs');
        $path = $this->storage->path($attachment);

        $sqlState = $this->sqlStateOfFailure(fn () => $this->connection->executeStatement(
            'DELETE FROM comment WHERE id = ?',
            [$comment->getId()],
        ));

        self::assertSame(self::FOREIGN_KEY_VIOLATION, $sqlState);
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM comment WHERE id = ?', $comment->getId()));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM attachment WHERE id = ?', $attachment->getId()));
        self::assertFileExists($path);
    }

    public function testOrmRemoveOfACommentWithAnAttachmentOutsideTheServiceFails(): void
    {
        $comment = $this->newComment('with an image');
        $attachment = $this->storage->storeForComment($comment, $this->author, 'screen.png', "\x89PNG\r\n\x1a\nfake");
        $path = $this->storage->path($attachment);
        $commentId = $comment->getId();
        $attachmentId = $attachment->getId();

        $failed = false;
        $this->connection->beginTransaction();
        try {
            $this->entityManager->remove($comment);
            $this->entityManager->flush();
        } catch (ForeignKeyConstraintViolationException) {
            $failed = true;
        } finally {
            $this->connection->rollBack();
        }

        self::assertTrue($failed, 'Removing a comment with attachments outside CommentDeletion must fail.');
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM comment WHERE id = ?', $commentId));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM attachment WHERE id = ?', $attachmentId));
        self::assertFileExists($path);
    }

    public function testSqlDeleteOfACommentWithoutAttachmentSucceeds(): void
    {
        $comment = $this->newComment('plain text');

        $deleted = $this->connection->executeStatement('DELETE FROM comment WHERE id = ?', [$comment->getId()]);

        self::assertSame(1, (int) $deleted);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM comment WHERE id = ?', $comment->getId()));
    }

    // ------------------------------------------------- legitimate deletions still work

    public function testCommentDeletionServiceStillDeletesRowsAndFiles(): void
    {
        $comment = $this->newComment('with a file');
        $attachment = $this->storage->storeForComment($comment, $this->author, 'logs.txt', 'some logs');
        $path = $this->storage->path($attachment);
        $commentId = $comment->getId();
        $attachmentId = $attachment->getId();

        self::getContainer()->get(CommentDeletion::class)->delete($comment);
        $this->entityManager->clear();

        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM comment WHERE id = ?', $commentId));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM attachment WHERE id = ?', $attachmentId));
        self::assertFileDoesNotExist($path);
    }

    public function testDeletingATaskStillCascadesToItsCommentsAndAllItsAttachments(): void
    {
        $comment = $this->newComment('with a file');
        $this->storage->storeForComment($comment, $this->author, 'comment.txt', 'comment');
        $this->storage->storeForTask($this->task, $this->author, 'direct.txt', 'direct');
        $this->storage->storeForDescription($this->task, $this->author, 'description.png', 'description');
        $taskId = $this->task->getId();

        $this->connection->executeStatement('DELETE FROM task WHERE id = ?', [$taskId]);

        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM task WHERE id = ?', $taskId));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM comment WHERE task_id = ?', $taskId));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM attachment WHERE task_id = ?', $taskId));
    }

    // ------------------------------------------------- schema and migration

    public function testForeignKeysOfAttachmentAreDeclaredInTheDatabase(): void
    {
        self::assertSame('r', $this->onDeleteAction('comment_id'), 'attachment.comment_id is ON DELETE RESTRICT');
        self::assertSame('c', $this->onDeleteAction('task_id'), 'attachment.task_id stays ON DELETE CASCADE');
    }

    public function testCommentAssociationIsMappedOnDeleteRestrict(): void
    {
        $joinColumns = $this->entityManager->getClassMetadata(Attachment::class)->getAssociationMapping('comment')->joinColumns;

        self::assertCount(1, $joinColumns);
        self::assertSame('RESTRICT', strtoupper((string) $joinColumns[0]->onDelete));
    }

    public function testSchemaIsValid(): void
    {
        $tester = $this->runConsoleCommand('doctrine:schema:validate', []);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    public function testMigrationIsReversibleOnAPopulatedDatabase(): void
    {
        $version = $this->restrictMigrationVersion();

        $comment = $this->newComment('kept');
        $attachment = $this->storage->storeForComment($comment, $this->author, 'logs.txt', 'some logs');
        $commentId = $comment->getId();
        $attachmentId = $attachment->getId();

        $down = $this->runConsoleCommand('doctrine:migrations:execute', ['versions' => [$version], '--down' => true]);
        self::assertSame(Command::SUCCESS, $down->getStatusCode(), $down->getDisplay());
        self::assertSame('c', $this->onDeleteAction('comment_id'), 'down() restores ON DELETE CASCADE');
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM attachment WHERE id = ? AND comment_id = ?', $attachmentId, $commentId));

        // A migration instance is frozen once executed: reboot the kernel (the DAMA transaction
        // is kept) so that up() runs on a fresh instance, as it would in a new process.
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);

        $up = $this->runConsoleCommand('doctrine:migrations:execute', ['versions' => [$version], '--up' => true]);
        self::assertSame(Command::SUCCESS, $up->getStatusCode(), $up->getDisplay());
        self::assertSame('r', $this->onDeleteAction('comment_id'), 'up() restores ON DELETE RESTRICT');
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM attachment WHERE id = ? AND comment_id = ?', $attachmentId, $commentId));
        self::assertSame('c', $this->onDeleteAction('task_id'));
    }

    // ------------------------------------------------- helpers

    private function newComment(string $text): Comment
    {
        $comment = new Comment($this->task, $this->author, ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]]);
        $this->entityManager->persist($comment);
        $this->entityManager->flush();

        return $comment;
    }

    /**
     * Runs a statement expected to fail inside a savepoint and returns its SQLSTATE
     * (null when it did not fail).
     */
    private function sqlStateOfFailure(callable $statement): ?string
    {
        $this->connection->beginTransaction();
        try {
            $statement();
        } catch (DriverException $exception) {
            return $exception->getSQLState();
        } finally {
            $this->connection->rollBack();
        }

        return null;
    }

    private function countRows(string $sql, int ...$parameters): int
    {
        return (int) $this->connection->fetchOne($sql, $parameters);
    }

    /**
     * pg_constraint.confdeltype of the single foreign key on the given attachment column
     * ('c' cascade, 'r' restrict, 'a' no action, ...).
     */
    private function onDeleteAction(string $column): string
    {
        $actions = $this->connection->fetchFirstColumn(
            "SELECT c.confdeltype FROM pg_constraint c
             JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)
             WHERE c.conrelid = 'attachment'::regclass AND c.contype = 'f' AND a.attname = ?",
            [$column],
        );

        self::assertCount(1, $actions, sprintf('exactly one foreign key on attachment.%s', $column));

        return (string) $actions[0];
    }

    /**
     * Runs the command through the console application, so that console events are dispatched
     * (DoctrineMigrationsBundle hides its doctrine_migration_versions table from
     * doctrine:schema:validate on ConsoleEvents::COMMAND only).
     *
     * @param array<string, mixed> $input
     */
    private function runConsoleCommand(string $name, array $input): ApplicationTester
    {
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => $name] + $input, ['interactive' => false]);

        return $tester;
    }

    /**
     * The FQCN of the TASK 135 migration, found by the SQL re-creating the comment_id foreign key.
     */
    private function restrictMigrationVersion(): string
    {
        $directory = self::getContainer()->getParameter('kernel.project_dir').'/src/Migrations';
        $found = [];
        foreach (glob($directory.'/Version*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            if (1 === preg_match('/FOREIGN\s+KEY\s*\(\s*comment_id\s*\)\s*REFERENCES\s+comment\s*\(\s*id\s*\)\s*ON\s+DELETE\s+RESTRICT/i', $source)) {
                $found[] = 'App\\Migrations\\'.basename($file, '.php');
            }
        }

        self::assertCount(1, $found, 'exactly one migration sets attachment.comment_id ON DELETE RESTRICT');

        return $found[0];
    }
}
