<?php

namespace App\Tests\Integration\Storage;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Developer\AvatarStorage;
use App\Service\Storage\UnreferencedStoredFiles;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * UnreferencedStoredFiles deletes the attachment and avatar files no row references, and only them.
 */
final class UnreferencedStoredFilesTest extends KernelTestCase
{
    use TestStorageDirectoryTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        self::wipeStorageDirectory();
    }

    protected function tearDown(): void
    {
        self::wipeStorageDirectory();
        parent::tearDown();
    }

    public function testDeletesOnlyTheUnreferencedFiles(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $developer = new Developer('author@example.com', 'Author');
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $task = new Task('Fix the login page', new Project('Kanbai'), new Team('Core'), new TaskType('Cleanup type'), $developer);
        foreach ([$developer, $task->getProject(), $task->getTeam(), $task->getType(), $task] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();

        $attachments = self::getContainer()->get(AttachmentStorage::class);
        $kept = $attachments->storeForTask($task, $developer, 'kept.txt', 'kept');
        $avatars = self::getContainer()->get(AvatarStorage::class);
        $avatarKey = $avatars->store(new \SplFileInfo(self::png()));
        $developer->setAvatar($avatarKey);
        $entityManager->flush();

        $root = self::storageDirectory();
        $orphan = $this->write($root, bin2hex(random_bytes(16)));
        $orphanAvatar = $this->write($root.\DIRECTORY_SEPARATOR.'avatars', bin2hex(random_bytes(16)));
        $misplaced = $root.\DIRECTORY_SEPARATOR.'ab'.\DIRECTORY_SEPARATOR.'cd'.str_repeat('0', 30);
        new Filesystem()->dumpFile($misplaced, 'key not matching its directory');

        $deleted = self::getContainer()->get(UnreferencedStoredFiles::class)->delete();

        self::assertSame(2, $deleted);
        self::assertFileDoesNotExist($orphan);
        self::assertFileDoesNotExist($orphanAvatar);
        self::assertFileExists($attachments->path($kept));
        self::assertNotNull($avatars->path($avatarKey));
        self::assertFileExists($misplaced);
    }

    public function testAMissingStorageDirectoryIsNotAnError(): void
    {
        self::assertSame(0, self::getContainer()->get(UnreferencedStoredFiles::class)->delete());
    }

    private function write(string $directory, string $key): string
    {
        $path = $directory.\DIRECTORY_SEPARATOR.substr($key, 0, 2).\DIRECTORY_SEPARATOR.$key;
        new Filesystem()->dumpFile($path, 'left behind');

        return $path;
    }

    private static function png(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'avatar');
        self::assertIsString($path);
        // 1x1 transparent PNG.
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=', true));

        return $path;
    }
}
