<?php

namespace App\Service\Storage;

use App\Entity\Attachment;
use App\Entity\Developer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Deletes the stored files that no database row references any more: attachment files
 * ("<storage dir>/<2 first key chars>/<key>", referenced by Attachment::storageKey) and avatars
 * ("<storage dir>/avatars/<2 first key chars>/<key>", referenced by Developer::avatar).
 *
 * Only files named like a storage key are considered; anything else in the storage directory is
 * left alone. Not safe while the application writes to the storage (a file is stored before its
 * row is committed): meant for the dev seed (doctrine:fixtures:load), see SeedStorageCleanupListener.
 */
final readonly class UnreferencedStoredFiles
{
    private const string KEY_PATTERN = '/^[0-9a-f]{32}$/';
    private const string AVATARS = 'avatars';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private Filesystem $filesystem,
        #[Autowire(param: 'kanbai.storage_dir')]
        private string $storageDirectory,
    ) {
    }

    /**
     * @return int the number of deleted files
     */
    public function delete(): int
    {
        $root = rtrim($this->storageDirectory, '/\\');

        $attachments = $this->entityManager->createQuery('SELECT a.storageKey FROM '.Attachment::class.' a')->getSingleColumnResult();
        $avatars = $this->entityManager->createQuery('SELECT d.avatar FROM '.Developer::class.' d WHERE d.avatar IS NOT NULL')->getSingleColumnResult();

        return $this->deleteUnreferencedIn($root, $attachments)
            + $this->deleteUnreferencedIn($root.\DIRECTORY_SEPARATOR.self::AVATARS, $avatars);
    }

    /**
     * @param list<string> $referenced the storage keys still referenced
     */
    private function deleteUnreferencedIn(string $directory, array $referenced): int
    {
        $known = array_flip($referenced);
        $deleted = 0;
        foreach (is_dir($directory) ? (scandir($directory) ?: []) : [] as $prefix) {
            $prefixDirectory = $directory.\DIRECTORY_SEPARATOR.$prefix;
            if (1 !== preg_match('/^[0-9a-f]{2}$/', $prefix) || !is_dir($prefixDirectory)) {
                continue;
            }
            foreach (scandir($prefixDirectory) ?: [] as $name) {
                $path = $prefixDirectory.\DIRECTORY_SEPARATOR.$name;
                if (1 === preg_match(self::KEY_PATTERN, $name) && str_starts_with($name, $prefix) && is_file($path) && !isset($known[$name])) {
                    $this->filesystem->remove($path);
                    ++$deleted;
                }
            }
        }

        return $deleted;
    }
}
