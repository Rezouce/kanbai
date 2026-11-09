<?php

namespace App\Tests\Integration\Comments;

use App\Domain\RichText\Exception\InvalidRichTextException;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Repository\AttachmentRepository;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Comment\Comments;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 105: Comments::addWithFiles(Task, Developer, array $content, list<array{name, content}> $files)
 * resolves the references of the content to its files.
 *
 * An "image" / "attachment" node with the attribute "fileIndex" (0-based integer index in $files)
 * is rewritten as {"attachmentId": <id of the attachment stored for that file>} ("fileIndex" removed,
 * other attributes kept), in the same transaction as the comment and its attachments; the final
 * content is checked by RichTextValidator (context comment, the new comment). An invalid index
 * throws InvalidRichTextException and nothing is kept: no comment, no attachment row, no file.
 */
final class CommentsWithFilesTest extends KernelTestCase
{
    use TestStorageDirectoryTrait;

    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\x00\x01\x00\x00\x05\x00\x01\r\n-\xb4\x00\x00\x00\x00IEND\xaeB`\x82";

    private EntityManagerInterface $entityManager;
    private Comments $comments;
    private Developer $alice;
    private Task $task;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->comments = self::getContainer()->get(Comments::class);

        $suffix = bin2hex(random_bytes(4));
        $this->alice = new Developer($suffix.'-alice@example.com', 'Alice');
        $this->alice->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $project = new Project('Comment files '.$suffix);
        $team = new Team('Comment files team '.$suffix);
        $type = new TaskType('Comment files type '.$suffix);
        $association = new TeamTaskType($team, $type);
        $this->task = new Task('Fix the login page', $project, $team, $type, $this->alice);
        foreach ([$this->alice, $project, $team, $type, $association, $this->task] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
    }

    protected function tearDown(): void
    {
        self::wipeStorageDirectory();
        parent::tearDown();
    }

    public function testReferencesByIndexAreResolvedToTheAttachmentsOfTheComment(): void
    {
        $content = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Screen and logs']]],
            ['type' => 'image', 'attrs' => ['fileIndex' => 0, 'alt' => 'Screen']],
            ['type' => 'paragraph', 'content' => [['type' => 'attachment', 'attrs' => ['fileIndex' => 1]]]],
        ]];

        $comment = $this->comments->addWithFiles($this->task, $this->alice, $content, [
            ['name' => 'screen.png', 'content' => self::PNG],
            ['name' => 'logs.txt', 'content' => 'logs'],
        ]);

        $attachments = self::getContainer()->get(AttachmentRepository::class)->findByComment($comment);
        self::assertCount(2, $attachments);
        $stored = $comment->getContent();
        self::assertArrayNotHasKey('fileIndex', $stored['content'][1]['attrs']);
        self::assertSame($attachments[0]->getId(), $stored['content'][1]['attrs']['attachmentId']);
        self::assertSame('Screen', $stored['content'][1]['attrs']['alt']);
        self::assertSame($attachments[1]->getId(), $stored['content'][2]['content'][0]['attrs']['attachmentId']);
        self::assertSame(self::PNG, self::getContainer()->get(AttachmentStorage::class)->read($attachments[0]));

        $this->entityManager->clear();
        $reloaded = $this->connection()->fetchOne('SELECT content FROM comment WHERE id = ?', [$comment->getId()]);
        self::assertIsString($reloaded);
        self::assertStringNotContainsString('fileIndex', $reloaded);
    }

    public function testAnImageAloneByIndexIsNotAnEmptyComment(): void
    {
        $comment = $this->comments->addWithFiles(
            $this->task,
            $this->alice,
            ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['fileIndex' => 0]]]],
            [['name' => 'screen.png', 'content' => self::PNG]],
        );

        self::assertIsInt($comment->getContent()['content'][0]['attrs']['attachmentId']);
    }

    /**
     * @return iterable<string, array{mixed, int}>
     */
    public static function invalidIndexes(): iterable
    {
        yield 'out of range' => [2, 2];
        yield 'no file at all' => [0, 0];
        yield 'negative' => [-1, 1];
        yield 'not an integer' => ['0', 1];
    }

    #[DataProvider('invalidIndexes')]
    public function testAnInvalidIndexIsRefusedAndNothingIsKept(mixed $index, int $fileCount): void
    {
        $files = [];
        for ($i = 0; $i < $fileCount; ++$i) {
            $files[] = ['name' => 'file'.$i.'.txt', 'content' => 'content '.$i];
        }
        $content = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'See']]],
            ['type' => 'image', 'attrs' => ['fileIndex' => $index]],
        ]];
        $filesBefore = $this->storedFileCount();

        try {
            $this->comments->addWithFiles($this->task, $this->alice, $content, $files);
            self::fail('An invalid file index must be refused.');
        } catch (InvalidRichTextException) {
        }

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM comment WHERE task_id = ?', [$this->task->getId()]));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM attachment WHERE task_id = ?', [$this->task->getId()]));
        self::assertSame($filesBefore, $this->storedFileCount(),'No file may be left in the storage.');
    }

    private function storedFileCount(): int
    {
        $directory = self::storageDirectory();
        if (!is_dir($directory)) {
            return 0;
        }

        $count = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                ++$count;
            }
        }

        return $count;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
