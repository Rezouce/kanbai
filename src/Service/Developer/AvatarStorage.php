<?php

namespace App\Service\Developer;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Validator\Constraints\Image;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Stores developer avatar files: single entry point for writing, locating and deleting them.
 *
 * - Only raster images are accepted (Assert\Image restricted to MIME_TYPES, checked on the
 *   content, not on the name): an SVG can carry scripts, which would run on the application
 *   origin when the avatar URL is opened (stored XSS).
 * - Files are stored under an opaque random key (the Developer::avatar reference),
 *   in "<storage dir>/avatars/<2 first key chars>/<key>": never derived from a
 *   client-provided name, so no path traversal.
 * - The storage directory (parameter kanbai.storage_dir) is created when missing.
 * - The caller owns the database side: delete() the stored file if the row referencing
 *   it is not saved, and delete a replaced avatar only after the flush succeeded.
 */
final class AvatarStorage
{
    /** Accepted avatar formats: raster images only (no SVG). */
    public const array MIME_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    private const string SUBDIRECTORY = 'avatars';
    private const string KEY_PATTERN = '/^[0-9a-f]{32}$/';

    public function __construct(
        private readonly Filesystem $filesystem,
        private readonly ValidatorInterface $validator,
        #[Autowire(param: 'kanbai.storage_dir')]
        private readonly string $storageDirectory,
    ) {
    }

    /**
     * @throws ValidationFailedException when the file is not an image
     */
    public function validate(\SplFileInfo $file): void
    {
        $violations = $this->validator->validate($file, new Image(mimeTypes: self::MIME_TYPES));
        if (\count($violations) > 0) {
            throw new ValidationFailedException($file, $violations);
        }
    }

    /**
     * Validates then copies the file into the storage.
     *
     * @return string the reference to store in Developer::avatar
     *
     * @throws ValidationFailedException when the file is not an image
     */
    public function store(\SplFileInfo $file): string
    {
        $this->validate($file);

        $key = bin2hex(random_bytes(16));
        $this->filesystem->copy($file->getPathname(), $this->pathForKey($key), true);

        return $key;
    }

    /**
     * Absolute path of the stored avatar, or null when the reference is not one of
     * this storage (e.g. legacy/tampered value) or the file is missing.
     */
    public function path(string $reference): ?string
    {
        if (!self::isValidKey($reference)) {
            return null;
        }

        $path = $this->pathForKey($reference);

        return is_file($path) ? $path : null;
    }

    /**
     * Deletes the stored file (missing files and foreign references are ignored).
     */
    public function delete(string $reference): void
    {
        if (self::isValidKey($reference)) {
            $this->filesystem->remove($this->pathForKey($reference));
        }
    }

    private static function isValidKey(string $key): bool
    {
        return 1 === preg_match(self::KEY_PATTERN, $key);
    }

    private function pathForKey(string $key): string
    {
        // Keys are generated here; refuse anything else so a tampered row cannot point outside the storage.
        if (!self::isValidKey($key)) {
            throw new \UnexpectedValueException('Invalid avatar storage key.');
        }

        return rtrim($this->storageDirectory, '/\\').\DIRECTORY_SEPARATOR.self::SUBDIRECTORY
            .\DIRECTORY_SEPARATOR.substr($key, 0, 2).\DIRECTORY_SEPARATOR.$key;
    }
}
