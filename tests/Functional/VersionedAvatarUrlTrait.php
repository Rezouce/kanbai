<?php

namespace App\Tests\Functional;

use PHPUnit\Framework\Assert;

/**
 * TASK 081: avatar URLs are "/api/developers/{id}/avatar?v=<version>", the version being a
 * cache-buster that changes when the avatar is replaced.
 */
trait VersionedAvatarUrlTrait
{
    /**
     * Asserts that $url is the versioned avatar URL of developer $developerId and returns it, so
     * that it can be used as the expected value in a full-response comparison.
     */
    private static function assertVersionedAvatarUrl(?int $developerId, mixed $url): string
    {
        Assert::assertIsString($url);
        Assert::assertMatchesRegularExpression(
            '#^/api/developers/'.$developerId.'/avatar\?v=[A-Za-z0-9_-]+$#',
            $url,
            'The avatar URL must be "/api/developers/{id}/avatar" with a "?v=" cache-buster.',
        );

        return $url;
    }
}
