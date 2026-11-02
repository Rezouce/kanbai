<?php

namespace App\Service\Attachment;

use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Task;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mime\MimeTypeGuesserInterface;

/**
 * Stores attachment files outside the database and creates their Attachment rows:
 * single entry point for writing and reading attachment bytes.
 *
 * - Any format and any size are accepted (limits, if any, belong to the upload layer);
 *   files are stream-copied, never loaded in memory.
 * - Files are stored under an opaque random key (never derived from the original
 *   name, so no path traversal), in "<storage dir>/<2 first key chars>/<key>".
 * - The MIME type is detected from the content (application/octet-stream when unknown).
 * - The storage directory (parameter kanbai.storage_dir) is created when missing.
 */
final class AttachmentStorage
{
    private const string FALLBACK_MIME_TYPE = 'application/octet-stream';
    private const string KEY_PATTERN = '/^[0-9a-f]{32}$/';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Filesystem $filesystem,
        private readonly MimeTypeGuesserInterface $mimeTypeGuesser,
        #[Autowire(param: 'kanbai.storage_dir')]
        private readonly string $storageDirectory,
    ) {
    }

    /**
     * @param \SplFileInfo|string $content a file to copy, or the raw bytes
     */
    public function storeForTask(Task $task, Developer $uploadedBy, string $originalName, \SplFileInfo|string $content): Attachment
    {
        return $this->store(
            $content,
            static fn (string $mimeType, int $size, string $key): Attachment => Attachment::forTask($task, $uploadedBy, $originalName, $mimeType, $size, $key),
        );
    }

    /**
     * @param \SplFileInfo|string $content a file to copy, or the raw bytes
     */
    public function storeForDescription(Task $task, Developer $uploadedBy, string $originalName, \SplFileInfo|string $content): Attachment
    {
        return $this->store(
            $content,
            static fn (string $mimeType, int $size, string $key): Attachment => Attachment::forDescription($task, $uploadedBy, $originalName, $mimeType, $size, $key),
        );
    }

    /**
     * @param \SplFileInfo|string $content a file to copy, or the raw bytes
     */
    public function storeForDod(Task $task, Developer $uploadedBy, string $originalName, \SplFileInfo|string $content): Attachment
    {
        return $this->store(
            $content,
            static fn (string $mimeType, int $size, string $key): Attachment => Attachment::forDod($task, $uploadedBy, $originalName, $mimeType, $size, $key),
        );
    }

    /**
     * @param \SplFileInfo|string $content a file to copy, or the raw bytes
     */
    public function storeForComment(Comment $comment, Developer $uploadedBy, string $originalName, \SplFileInfo|string $content): Attachment
    {
        return $this->store(
            $content,
            static fn (string $mimeType, int $size, string $key): Attachment => Attachment::forComment($comment, $uploadedBy, $originalName, $mimeType, $size, $key),
        );
    }

    /**
     * Absolute path of the stored file (to stream it in a response, prefer this over read()).
     */
    public function path(Attachment $attachment): string
    {
        return $this->pathForKey($attachment->getStorageKey());
    }

    /**
     * Whole content of the stored file.
     *
     * @throws IOException when the file cannot be read
     */
    public function read(Attachment $attachment): string
    {
        $path = $this->path($attachment);
        $content = is_file($path) ? @file_get_contents($path) : false;
        if (false === $content) {
            throw new IOException(sprintf('Cannot read the file of attachment #%s.', $attachment->getId() ?? 'new'), path: $path);
        }

        return $content;
    }

    /**
     * Deletes the stored files (missing files are ignored). Only call this once the
     * attachment rows are deleted in the database.
     *
     * @param iterable<Attachment> $attachments
     */
    public function deleteFiles(iterable $attachments): void
    {
        $paths = [];
        foreach ($attachments as $attachment) {
            $paths[] = $this->path($attachment);
        }

        $this->filesystem->remove($paths);
    }

    /**
     * @param \Closure(string $mimeType, int $size, string $key): Attachment $createAttachment
     */
    private function store(\SplFileInfo|string $content, \Closure $createAttachment): Attachment
    {
        $key = bin2hex(random_bytes(16));
        $path = $this->pathForKey($key);

        if ($content instanceof \SplFileInfo) {
            $this->filesystem->copy($content->getPathname(), $path, true);
        } else {
            $this->filesystem->dumpFile($path, $content);
        }

        try {
            clearstatcache(true, $path);
            $size = filesize($path);
            if (false === $size) {
                throw new IOException('Cannot get the size of the stored file.', path: $path);
            }

            $attachment = $createAttachment($this->guessMimeType($path), $size, $key);
            $this->entityManager->persist($attachment);
            $this->entityManager->flush();
        } catch (\Throwable $exception) {
            // No row references the file: do not leave it behind.
            $this->filesystem->remove($path);

            throw $exception;
        }

        return $attachment;
    }

    private function guessMimeType(string $path): string
    {
        $mimeType = $this->mimeTypeGuesser->isGuesserSupported() ? $this->mimeTypeGuesser->guessMimeType($path) : null;

        return null === $mimeType || '' === $mimeType ? self::FALLBACK_MIME_TYPE : $mimeType;
    }

    private function pathForKey(string $key): string
    {
        // Keys are generated here; refuse anything else so a tampered row cannot point outside the storage.
        if (1 !== preg_match(self::KEY_PATTERN, $key)) {
            throw new \UnexpectedValueException('Invalid attachment storage key.');
        }

        return rtrim($this->storageDirectory, '/\\').\DIRECTORY_SEPARATOR.substr($key, 0, 2).\DIRECTORY_SEPARATOR.$key;
    }
}
