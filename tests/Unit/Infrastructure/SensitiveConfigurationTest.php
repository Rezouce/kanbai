<?php

namespace App\Tests\Unit\Infrastructure;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;

/**
 * TASK 078: no secret is tracked by git.
 *
 * Contract:
 * - .env.local and .env.*.local (where the dev/test values live) are git-ignored;
 * - no file tracked by git (`git ls-files`) contains one of the known, exposed default values
 *   (former APP_SECRET / MCP_TOKEN_ENCRYPTION_KEY values, the recipe's default database password).
 *   tasks/ is excluded: the task specifications quote the audit findings;
 * - the tracked .env files define no real-looking key (64 hex chars for MCP_TOKEN_ENCRYPTION_KEY,
 *   16+ hex chars for APP_SECRET): only empty values or explicit placeholders;
 * - README.md explains how to create .env.local / .env.test.local with these values;
 * - docs/deployment.md has a section on the rotation/regeneration of the keys and MCP tokens.
 *
 * The known values are split in this file so that it does not contain them itself.
 */
final class SensitiveConfigurationTest extends TestCase
{
    public function testLocalEnvironmentFilesAreIgnoredByGit(): void
    {
        $gitignore = file_get_contents(self::projectDir().'/.gitignore');
        self::assertIsString($gitignore);

        $lines = array_map('trim', explode("\n", $gitignore));

        self::assertContains('/.env.local', $lines);
        self::assertContains('/.env.*.local', $lines);
    }

    public function testNoTrackedFileContainsAKnownSecret(): void
    {
        $offenders = [];
        foreach (self::trackedFiles() as $file) {
            if (str_starts_with($file, 'tasks/')) {
                continue;
            }

            $path = self::projectDir().'/'.$file;
            if (!is_file($path)) {
                continue; // deleted in the working tree, not yet committed
            }

            $content = file_get_contents($path);
            self::assertIsString($content, $file);

            foreach (self::knownSecrets() as $label => $secret) {
                if (str_contains($content, $secret)) {
                    $offenders[] = \sprintf('%s contains %s', $file, $label);
                }
            }
        }

        self::assertSame([], $offenders, 'Known secrets are tracked by git: '.implode('; ', $offenders));
    }

    public function testTrackedEnvFilesDefineNoRealKey(): void
    {
        $envFiles = array_values(array_filter(
            self::trackedFiles(),
            static fn (string $file): bool => 1 === preg_match('#^\.env(\.[^/]+)?$#', $file),
        ));
        self::assertContains('.env', $envFiles);

        foreach ($envFiles as $file) {
            $content = file_get_contents(self::projectDir().'/'.$file);
            self::assertIsString($content, $file);

            $values = new Dotenv()->parse($content, $file);

            if (\array_key_exists('MCP_TOKEN_ENCRYPTION_KEY', $values)) {
                self::assertDoesNotMatchRegularExpression(
                    '/^[0-9a-f]{64}$/i',
                    $values['MCP_TOKEN_ENCRYPTION_KEY'],
                    \sprintf('%s defines a real MCP_TOKEN_ENCRYPTION_KEY: use a placeholder and put the value in an ignored .local file.', $file),
                );
            }

            if (\array_key_exists('APP_SECRET', $values)) {
                self::assertDoesNotMatchRegularExpression(
                    '/^[0-9a-f]{16,}$/i',
                    $values['APP_SECRET'],
                    \sprintf('%s defines a real APP_SECRET: use a placeholder and put the value in an ignored .local file.', $file),
                );
            }
        }
    }

    public function testComposeDoesNotDefaultToAKnownDatabasePassword(): void
    {
        $compose = file_get_contents(self::projectDir().'/compose.yaml');
        self::assertIsString($compose);

        self::assertStringNotContainsString('!Change'.'Me!', $compose);
    }

    public function testReadmeExplainsHowToCreateTheLocalEnvironmentFiles(): void
    {
        $readme = file_get_contents(self::projectDir().'/README.md');
        self::assertIsString($readme);

        self::assertStringContainsString('.env.local', $readme);
        self::assertStringContainsString('.env.test.local', $readme);
        self::assertStringContainsString('MCP_TOKEN_ENCRYPTION_KEY', $readme);
        self::assertStringContainsString('APP_SECRET', $readme);
        self::assertStringContainsString('DATABASE_URL', $readme);
    }

    public function testDeploymentDocumentsTheRegenerationOfKeysAndMcpTokens(): void
    {
        $doc = file_get_contents(self::projectDir().'/docs/deployment.md');
        self::assertIsString($doc);

        // A dedicated section (heading) on the rotation / regeneration of the keys.
        self::assertSame(
            1,
            preg_match('/^#{2,4} [^\n]*(rotat|regenerat|re-encrypt)/im', $doc),
            'docs/deployment.md must have a section (heading) on the rotation/regeneration of the keys and MCP tokens.',
        );
        self::assertStringContainsString('MCP_TOKEN_ENCRYPTION_KEY', $doc);
        self::assertStringContainsString('APP_SECRET', $doc);
    }

    /**
     * @return array<string, string>
     */
    private static function knownSecrets(): array
    {
        return [
            'the former dev MCP_TOKEN_ENCRYPTION_KEY' => 'a80b69c575551003b266aa85'.'d88f1fb00fd1a372d6c10717492a775b379c1745',
            'the former test MCP_TOKEN_ENCRYPTION_KEY' => '5d554ddc30c08278154e219c'.'18faf0893c0d51b7cc33634761c9461438807d46',
            'the former dev APP_SECRET' => '1b3760817582f57f'.'b82ec477cde1f810',
            'the former test APP_SECRET' => '$ecret'.'f0rt3st',
            'the default database password' => '!Change'.'Me!',
        ];
    }

    /**
     * @return list<string> paths relative to the project dir, with forward slashes
     */
    private static function trackedFiles(): array
    {
        $output = [];
        $exitCode = 0;
        exec('git -C '.escapeshellarg(self::projectDir()).' ls-files', $output, $exitCode);

        self::assertSame(0, $exitCode, 'git ls-files failed');
        self::assertNotEmpty($output);

        return array_values(array_filter(array_map('trim', $output), static fn (string $line): bool => '' !== $line));
    }

    private static function projectDir(): string
    {
        return \dirname(__DIR__, 3);
    }
}
