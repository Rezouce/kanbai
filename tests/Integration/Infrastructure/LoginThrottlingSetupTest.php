<?php

namespace App\Tests\Integration\Infrastructure;

use PHPUnit\Framework\TestCase;

/**
 * TASK 131: the rate limiter is installed through Flex (composer.json, composer.lock and the
 * accepted recipe in symfony.lock) and the limits are documented in docs/api.md.
 */
final class LoginThrottlingSetupTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../../';

    public function testRateLimiterIsRequiredLockedAndItsRecipeIsTracked(): void
    {
        $composer = $this->readJson('composer.json');
        self::assertArrayHasKey('symfony/rate-limiter', $composer['require'] ?? [], 'composer.json must require symfony/rate-limiter.');

        $lock = $this->readJson('composer.lock');
        $lockedPackages = array_column($lock['packages'] ?? [], 'name');
        self::assertContains('symfony/rate-limiter', $lockedPackages, 'composer.lock is not up to date.');

        $symfonyLock = $this->readJson('symfony.lock');
        self::assertArrayHasKey('symfony/rate-limiter', $symfonyLock, 'symfony.lock does not track symfony/rate-limiter.');
    }

    public function testLimitsAreDocumented(): void
    {
        $doc = (string) file_get_contents(self::ROOT.'docs/api.md');

        $login = $this->section($doc, '### `POST /api/login`');
        self::assertStringContainsString('429', $login, 'The login throttling (429) is not documented in the POST /api/login section.');

        foreach (['### `POST /api/invitations/{token}/accept`', '### `POST /api/password-resets/{token}`'] as $heading) {
            self::assertMatchesRegularExpression('/\b12 characters\b/', $this->section($doc, $heading), \sprintf('The 12-character minimum is not documented under %s.', $heading));
        }
    }

    private function section(string $doc, string $heading): string
    {
        $start = strpos($doc, $heading);
        self::assertNotFalse($start, \sprintf('docs/api.md has no "%s" section.', $heading));
        $end = strpos($doc, "\n#", $start + \strlen($heading));

        return false === $end ? substr($doc, $start) : substr($doc, $start, $end - $start);
    }

    /**
     * @return array<string, mixed>
     */
    private function readJson(string $file): array
    {
        $decoded = json_decode((string) file_get_contents(self::ROOT.$file), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
