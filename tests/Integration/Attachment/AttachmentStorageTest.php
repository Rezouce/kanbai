<?php

namespace App\Tests\Integration\Attachment;

use App\Domain\Attachment\AttachmentContext;
use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Service\Attachment\AttachmentStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class AttachmentStorageTest extends KernelTestCase
{
    use TestStorageDirectoryTrait;

    /** Smallest valid PNG (1x1 transparent pixel). */
    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\x00\x01\x00\x00\x05\x00\x01\r\n-\xb4\x00\x00\x00\x00IEND\xaeB`\x82";

    private EntityManagerInterface $entityManager;
    private AttachmentStorage $storage;
    private Task $task;
    private Developer $uploader;
    private ?string $temporaryFile = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->storage = self::getContainer()->get(AttachmentStorage::class);

        $creator = $this->newDeveloper('creator@example.com', 'Creator');
        $this->uploader = $this->newDeveloper('uploader@example.com', 'Uploader');
        $project = new Project('Kanbai');
        $team = new Team('Core');
        $type = new TaskType('Task 008 storage type');
        $this->entityManager->persist($project);
        $this->entityManager->persist($team);
        $this->entityManager->persist($type);
        $this->task = new Task('Fix the login page', $project, $team, $type, $creator);
        $this->entityManager->persist($this->task);
        $this->entityManager->flush();
    }

    protected function tearDown(): void
    {
        if (null !== $this->temporaryFile && is_file($this->temporaryFile)) {
            unlink($this->temporaryFile);
        }
        self::wipeStorageDirectory();
        parent::tearDown();
    }

    private function newDeveloper(string $email, string $name): Developer
    {
        $developer = new Developer($email, $name);
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    private function reload(Attachment $attachment): Attachment
    {
        $id = $attachment->getId();
        self::assertIsInt($id);
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Attachment::class, $id);
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    public function testStoringContentPersistsTheAttachmentAndWritesTheFile(): void
    {
        $attachment = $this->storage->storeForTask($this->task, $this->uploader, 'notes.txt', 'Hello Kanbai');

        self::assertIsInt($attachment->getId(), 'The attachment must be persisted and flushed.');
        self::assertSame(AttachmentContext::Task, $attachment->getContext());
        self::assertSame(12, $attachment->getSize());
        self::assertSame('Hello Kanbai', $this->storage->read($attachment));
        self::assertFileExists($this->storage->path($attachment));
        self::assertPathIsInsideStorage($this->storage->path($attachment));

        $reloaded = $this->reload($attachment);
        self::assertSame($this->task->getId(), $reloaded->getTask()->getId());
        self::assertSame($this->uploader->getId(), $reloaded->getUploadedBy()->getId());
        self::assertSame('notes.txt', $reloaded->getOriginalName());
        self::assertSame(12, $reloaded->getSize());
        self::assertSame($attachment->getStorageKey(), $reloaded->getStorageKey());
        self::assertSame('Hello Kanbai', $this->storage->read($reloaded));
    }

    public function testEachContextHasItsStoreMethod(): void
    {
        $comment = new Comment($this->task, $this->uploader, ['type' => 'doc', 'content' => []]);
        $this->entityManager->persist($comment);
        $this->entityManager->flush();

        $direct = $this->storage->storeForTask($this->task, $this->uploader, 'a.txt', 'a');
        $description = $this->storage->storeForDescription($this->task, $this->uploader, 'b.txt', 'b');
        $dod = $this->storage->storeForDod($this->task, $this->uploader, 'c.txt', 'c');
        $commentAttachment = $this->storage->storeForComment($comment, $this->uploader, 'd.txt', 'd');

        self::assertSame(AttachmentContext::Task, $direct->getContext());
        self::assertSame(AttachmentContext::Description, $description->getContext());
        self::assertSame(AttachmentContext::Dod, $dod->getContext());
        self::assertSame(AttachmentContext::Comment, $commentAttachment->getContext());
        self::assertSame($comment, $commentAttachment->getComment());
        self::assertSame($this->task, $commentAttachment->getTask());

        foreach ([$direct, $description, $dod, $commentAttachment] as $attachment) {
            self::assertIsInt($attachment->getId());
        }
        self::assertSame('d', $this->storage->read($commentAttachment));
    }

    public function testStoringAFileKeepsItsBytes(): void
    {
        $this->temporaryFile = tempnam(sys_get_temp_dir(), 'kanbai');
        self::assertIsString($this->temporaryFile);
        file_put_contents($this->temporaryFile, self::PNG);

        $attachment = $this->storage->storeForDescription($this->task, $this->uploader, 'pixel.png', new \SplFileInfo($this->temporaryFile));

        self::assertSame(self::PNG, $this->storage->read($attachment));
        self::assertSame(\strlen(self::PNG), $attachment->getSize());
        self::assertSame('pixel.png', $attachment->getOriginalName());
        self::assertSame('image/png', $attachment->getMimeType());
    }

    public function testMimeTypeIsDetectedFromTheContent(): void
    {
        $image = $this->storage->storeForTask($this->task, $this->uploader, 'no-extension', self::PNG);
        $text = $this->storage->storeForTask($this->task, $this->uploader, 'readme', "Plain text\n");

        self::assertSame('image/png', $image->getMimeType());
        self::assertSame('text/plain', $text->getMimeType());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function anyFormat(): iterable
    {
        yield 'executable' => ['setup.exe', "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xff\xff"];
        yield 'unknown extension' => ['data.xyz', 'whatever'];
        yield 'no extension' => ['Makefile', "all:\n\techo ok\n"];
        yield 'binary bytes' => ['random.bin', "\x00\x01\x02\xfe\xff\x00\x80binary\x00"];
        yield 'script' => ['deploy.sh', "#!/bin/sh\nrm -rf /tmp/x\n"];
        yield 'empty file' => ['empty.txt', ''];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('anyFormat')]
    public function testAnyFileFormatIsAccepted(string $originalName, string $content): void
    {
        $attachment = $this->storage->storeForTask($this->task, $this->uploader, $originalName, $content);

        self::assertIsInt($attachment->getId());
        self::assertSame($originalName, $attachment->getOriginalName());
        self::assertSame(\strlen($content), $attachment->getSize());
        self::assertNotSame('', $attachment->getMimeType());
        self::assertSame($content, $this->storage->read($attachment));
    }

    public function testAFileOfSeveralMegabytesIsAccepted(): void
    {
        $content = random_bytes(5 * 1024 * 1024);

        $attachment = $this->storage->storeForTask($this->task, $this->uploader, 'big.bin', $content);

        self::assertSame(5 * 1024 * 1024, $attachment->getSize());
        self::assertSame(5 * 1024 * 1024, filesize($this->storage->path($attachment)));
        self::assertSame(hash('sha256', $content), hash_file('sha256', $this->storage->path($attachment)));
    }

    public function testStorageKeysAreUniqueAndOpaque(): void
    {
        $first = $this->storage->storeForTask($this->task, $this->uploader, 'report.pdf', 'same');
        $second = $this->storage->storeForTask($this->task, $this->uploader, 'report.pdf', 'same');

        self::assertNotSame('', $first->getStorageKey());
        self::assertNotSame($first->getStorageKey(), $second->getStorageKey());
        self::assertNotSame($this->storage->path($first), $this->storage->path($second));
        self::assertStringNotContainsString('report', $first->getStorageKey());
        self::assertSame('same', $this->storage->read($first));
        self::assertSame('same', $this->storage->read($second));
    }

    public function testOriginalNameCannotEscapeTheStorageDirectory(): void
    {
        $attachment = $this->storage->storeForTask($this->task, $this->uploader, '../../../evil.php', '<?php echo 1;');

        self::assertPathIsInsideStorage($this->storage->path($attachment));
        self::assertSame('<?php echo 1;', $this->storage->read($attachment));
    }

    public function testStorageDirectoryIsCreatedWhenMissing(): void
    {
        self::wipeStorageDirectory();
        self::assertDirectoryDoesNotExist(self::storageDirectory());

        $attachment = $this->storage->storeForTask($this->task, $this->uploader, 'a.txt', 'a');

        self::assertSame('a', $this->storage->read($attachment));
    }
}
