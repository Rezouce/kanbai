<?php

namespace App\Command;

use App\Entity\Attachment;
use App\Service\Attachment\AttachmentStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Read-only consistency check between the attachment table and the storage directory
 * ("<storage dir>/<2 first key chars>/<key>"): lists the files without row and the rows
 * without file. Exits with FAILURE when at least one anomaly is found (usable from a cron).
 * Other directories of the storage (e.g. avatars) are ignored.
 */
#[AsCommand(name: 'app:attachments:check-orphans', description: 'Lists the stored files without attachment row and the attachment rows without file (read-only)')]
final class CheckOrphanAttachmentsCommand extends Command
{
    private const string KEY_PATTERN = '/^[0-9a-f]{32}$/';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AttachmentStorage $storage,
        #[Autowire(param: 'kanbai.storage_dir')]
        private readonly string $storageDirectory,
    ) {
        parent::__construct();
    }

    public function __invoke(SymfonyStyle $io): int
    {
        /** @var array<string, string> $files storage key => path relative to the storage directory */
        $files = [];
        $root = rtrim($this->storageDirectory, '/\\');
        foreach (is_dir($root) ? (scandir($root) ?: []) : [] as $prefix) {
            if (1 !== preg_match('/^[0-9a-f]{2}$/', $prefix) || !is_dir($root.\DIRECTORY_SEPARATOR.$prefix)) {
                continue;
            }
            foreach (scandir($root.\DIRECTORY_SEPARATOR.$prefix) ?: [] as $name) {
                if (1 === preg_match(self::KEY_PATTERN, $name) && str_starts_with($name, $prefix) && is_file($root.\DIRECTORY_SEPARATOR.$prefix.\DIRECTORY_SEPARATOR.$name)) {
                    $files[$name] = $prefix.'/'.$name;
                }
            }
        }

        /** @var list<array{int, string}> $missing */
        $missing = [];
        $known = [];
        $query = $this->entityManager->createQuery('SELECT a FROM '.Attachment::class.' a ORDER BY a.id');
        foreach ($query->toIterable() as $attachment) {
            $known[$attachment->getStorageKey()] = true;
            try {
                $exists = is_file($this->storage->path($attachment));
            } catch (\UnexpectedValueException) {
                $exists = false;
            }
            if (!$exists) {
                $missing[] = [(int) $attachment->getId(), $attachment->getStorageKey()];
            }
            $this->entityManager->detach($attachment);
        }

        $orphans = array_diff_key($files, $known);

        if ([] !== $orphans) {
            $io->section(sprintf('%d file(s) without attachment row', \count($orphans)));
            $io->listing(array_values($orphans));
        }
        if ([] !== $missing) {
            $io->section(sprintf('%d attachment row(s) without file', \count($missing)));
            $io->table(['Attachment id', 'Storage key'], $missing);
        }

        if ([] === $orphans && [] === $missing) {
            $io->success('Attachments rows and stored files are consistent.');

            return Command::SUCCESS;
        }

        $io->error('Inconsistencies found (nothing was changed).');

        return Command::FAILURE;
    }
}
