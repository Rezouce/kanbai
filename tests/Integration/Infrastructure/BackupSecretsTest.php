<?php

namespace App\Tests\Integration\Infrastructure;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * TASK 137: bin/backup.sh and bin/restore.sh never pass the database password on a command
 * line (docker exec -e PGPASSWORD=..., pg_dump argument, env prefix PGPASSWORD=...): the
 * secret goes through a .pgpass file (PGPASSFILE), mounted read-only or written to a protected
 * file, as the implementation chooses. docs/deployment.md documents the method.
 *
 * Two kinds of checks:
 * - static review of the scripts (comments ignored, continuation lines joined);
 * - execution of both scripts with fake docker, pg_dump, pg_restore and psql on the PATH that record
 *   their arguments and whether PGPASSWORD is in their environment: the password of
 *   DATABASE_URL must never show up there. The POSIX sh is looked up on the PATH, then (on
 *   Windows, TASK 181) in the usual Git for Windows locations; skipped only when none exists.
 *
 * The full restore round trip (bin/test-backup.sh, real PostgreSQL in docker) is a manual
 * check recorded in PROGRESS.md, not part of this suite.
 */
final class BackupSecretsTest extends TestCase
{
    private const string PASSWORD = 'Pr0be137s3cretXyz';

    private const array SCRIPTS = ['bin/backup.sh', 'bin/restore.sh'];

    /**
     * Variables holding the password or a string containing it. Names containing PASS are
     * included, except paths (PGPASSFILE, PASS_FILE, ...).
     */
    private const string SECRET_VARIABLE = '/\$\{?(?:DATABASE_URL|userinfo|rest|(?![A-Za-z_]*(?:FILE|PATH|DIR))[A-Za-z_]*PASS[A-Za-z0-9_]*)\b/i';

    private ?string $workDir = null;

    protected function tearDown(): void
    {
        if (null !== $this->workDir) {
            (new Filesystem())->remove($this->workDir);
            $this->workDir = null;
        }
    }

    /** @return iterable<string, array{string}> */
    public static function scripts(): iterable
    {
        foreach (self::SCRIPTS as $script) {
            yield $script => [$script];
        }
    }

    #[DataProvider('scripts')]
    public function testPgpasswordIsNeverPassedToACommand(string $script): void
    {
        foreach (self::logicalLines($script) as $line) {
            self::assertDoesNotMatchRegularExpression(
                '/\bPGPASSWORD\b/',
                $line,
                \sprintf('%s still passes PGPASSWORD (docker exec -e, env prefix or export): %s', $script, $line),
            );
        }
    }

    #[DataProvider('scripts')]
    public function testThePasswordIsNeverExpandedInACommandArgument(string $script): void
    {
        foreach (self::logicalLines($script) as $line) {
            foreach (self::simpleCommands($line) as $command) {
                if (!preg_match(self::SECRET_VARIABLE, $command)) {
                    continue;
                }
                if (self::isPureAssignment($command)) {
                    continue;
                }
                $first = strtok(ltrim($command, " \t!({"), " \t");
                if (\in_array($first, [':', 'case', 'test', '[', '[[', 'local', 'readonly', 'unset', 'read'], true)) {
                    continue;
                }
                // printf/echo are shell builtins (no process): allowed only to write the secret
                // into a file or a pipe, never to the output (cron log).
                if (\in_array($first, ['printf', 'echo'], true) && preg_match('/>|\|/', $line)) {
                    continue;
                }

                self::fail(\sprintf('%s expands the password in a command line (visible in ps): %s', $script, $command));
            }
        }
    }

    #[DataProvider('scripts')]
    public function testTheSecretGoesThroughAProtectedPgpassFile(string $script): void
    {
        $code = implode("\n", self::logicalLines($script));

        self::assertMatchesRegularExpression(
            '/PGPASSFILE|\.pgpass/',
            $code,
            \sprintf('%s must hand the password to PostgreSQL through a .pgpass file (PGPASSFILE).', $script),
        );

        foreach (self::logicalLines($script) as $line) {
            if (preg_match('/^\s*(?:printf|echo)\b/', $line) && preg_match(self::SECRET_VARIABLE, $line) && str_contains($line, '>')) {
                self::assertMatchesRegularExpression(
                    '/\bumask\s+0?077\b|\bchmod\s+(?:0?600|0?400|go-rwx|go=|u=rw?,go=)/',
                    $code,
                    \sprintf('%s writes the password to a file without restricting its permissions (umask 077 or chmod 600): %s', $script, $line),
                );
            }
            if (preg_match('/\bdocker\b.*(?:\s-v\s|--volume|--mount)/', $line) && preg_match('/pgpass/i', $line)) {
                self::assertMatchesRegularExpression(
                    '/:ro\b|readonly|read-only/',
                    $line,
                    \sprintf('%s mounts the .pgpass file without read-only: %s', $script, $line),
                );
            }
        }
    }

    public function testRunningTheScriptsNeverExposesThePassword(): void
    {
        $sh = self::findPosixSh();
        if (null === $sh) {
            self::markTestSkipped('No POSIX sh available to run bin/backup.sh and bin/restore.sh.');
        }

        $fs = new Filesystem();
        $this->workDir = sys_get_temp_dir().'/kanbai-backup-secrets-'.bin2hex(random_bytes(6));
        $work = str_replace('\\', '/', $this->workDir);
        $fs->mkdir([$work.'/stubs', $work.'/log', $work.'/storage/ab']);
        $fs->dumpFile($work.'/storage/ab/abcdef', 'attachment');

        $recorder = <<<'SH'
            #!/bin/sh
            # Fake %s: records its arguments and whether PGPASSWORD is in its environment.
            {
                printf '%%s' '%s'
                for a in "$@"; do printf ' [%%s]' "$a"; done
                printf '\n'
                if [ -n "${PGPASSWORD+x}" ]; then printf 'ENV PGPASSWORD=%%s\n' "$PGPASSWORD"; fi
            } >> "$KANBAI_TEST_LOG"
            cat > /dev/null
            case " $* " in
                *" --data-only "*) ;;
                *pg_tables*) printf '0\n' ;;
                *pg_dump*) printf 'FAKEDUMP' ;;
            esac
            exit 0
            SH;
        foreach (['docker', 'pg_dump', 'pg_restore', 'psql'] as $tool) {
            $body = \sprintf($recorder, $tool, $tool);
            if ('pg_dump' === $tool) {
                $body = str_replace('*pg_dump*)', '*)', $body);
            }
            $fs->dumpFile($work.'/stubs/'.$tool, $body);
            $fs->chmod($work.'/stubs/'.$tool, 0755);
        }
        $fs->dumpFile($work.'/run.sh', "#!/bin/sh\nPATH=\"\$(cd \"\$(dirname \"\$0\")\" && pwd)/stubs:\$PATH\"\nexport PATH\nexec sh \"\$@\"\n");

        $root = str_replace('\\', '/', \dirname(__DIR__, 3));
        $databaseUrl = 'postgresql://app:'.self::PASSWORD.'@127.0.0.1:5432/kanbai?serverVersion=16&charset=utf8';
        $log = $work.'/log/calls.log';

        foreach (['container' => 'kanbai-database-probe', 'host' => ''] as $mode => $container) {
            $backupRoot = $work.'/backups-'.$mode;
            $env = [
                'DATABASE_URL' => $databaseUrl,
                'KANBAI_STORAGE_DIR' => $work.'/storage',
                'KANBAI_PG_CONTAINER' => $container,
                'KANBAI_TEST_LOG' => $log,
                'PGPASSWORD' => false,
                'PGPASSFILE' => false,
            ] + self::pathWith(\dirname($sh));

            $backup = new Process([$sh, $work.'/run.sh', $root.'/bin/backup.sh', $backupRoot], $root, $env, '', 60);
            $backup->run();
            self::assertSame(0, $backup->getExitCode(), \sprintf("backup.sh failed (%s mode):\n%s", $mode, $backup->getErrorOutput()));

            $dirs = glob($backupRoot.'/*', \GLOB_ONLYDIR) ?: [];
            self::assertCount(1, $dirs, \sprintf('backup.sh (%s mode) must create one backup directory.', $mode));

            $restore = new Process(
                [$sh, $work.'/run.sh', $root.'/bin/restore.sh', $dirs[0]],
                $root,
                ['KANBAI_STORAGE_DIR' => $work.'/restored-'.$mode] + $env,
                '',
                60,
            );
            $restore->run();
            self::assertSame(0, $restore->getExitCode(), \sprintf("restore.sh failed (%s mode):\n%s", $mode, $restore->getErrorOutput()));

            foreach ($this->filesUnder($backupRoot) as $file) {
                self::assertStringNotContainsString(self::PASSWORD, (string) file_get_contents($file), \sprintf('The password must not be stored in the backup (%s).', $file));
            }
        }

        $calls = (string) @file_get_contents($log);
        self::assertStringContainsString('pg_restore', $calls, 'The fake PostgreSQL tools were not called.');
        self::assertStringNotContainsString(self::PASSWORD, $calls, "The password reached a command line or the environment of docker/pg_dump/pg_restore:\n".$calls);
        self::assertStringNotContainsString('PGPASSWORD', $calls, "PGPASSWORD must not be used:\n".$calls);
    }

    public function testDeploymentDocumentationDescribesTheSecretPassing(): void
    {
        $doc = (string) file_get_contents(\dirname(__DIR__, 3).'/docs/deployment.md');
        self::assertSame(1, preg_match('/^## Backups\b.*?(?=^## )/ms', $doc, $match), 'docs/deployment.md has no "## Backups" section.');
        $section = $match[0];

        self::assertMatchesRegularExpression('/\.pgpass|PGPASSFILE/', $section, 'The Backups section must document the .pgpass / PGPASSFILE method.');
        self::assertMatchesRegularExpression('/\b0?600\b|\b0?400\b|read-only|:ro\b/i', $section, 'The Backups section must say how the password file is protected (0600 or read-only mount).');
        self::assertMatchesRegularExpression('/command line|process list|`ps`|argument/i', $section, 'The Backups section must state that the password never appears on a command line.');
        self::assertDoesNotMatchRegularExpression('/\bPGPASSWORD=/', $section, 'The Backups section must not recommend PGPASSWORD=...');
    }

    /**
     * POSIX sh on the PATH or, on Windows, the one shipped with Git for Windows (usr\bin, then
     * bin), found next to git.exe or under the usual installation directories.
     */
    private static function findPosixSh(): ?string
    {
        $finder = new ExecutableFinder();
        $sh = $finder->find('sh');
        if (null !== $sh || '\\' !== \DIRECTORY_SEPARATOR) {
            return $sh;
        }

        $roots = [];
        $git = $finder->find('git');
        if (null !== $git) {
            // <root>\cmd\git.exe, <root>\bin\git.exe or <root>\mingw64\bin\git.exe
            $roots[] = \dirname($git, 2);
            $roots[] = \dirname($git, 3);
        }
        foreach (['ProgramW6432', 'ProgramFiles', 'ProgramFiles(x86)'] as $variable) {
            $dir = getenv($variable);
            if (\is_string($dir) && '' !== $dir) {
                $roots[] = $dir.'\Git';
            }
        }
        $localAppData = getenv('LOCALAPPDATA');
        if (\is_string($localAppData) && '' !== $localAppData) {
            $roots[] = $localAppData.'\Programs\Git';
        }

        $dirs = [];
        foreach (array_unique($roots) as $root) {
            $dirs[] = $root.'\usr\bin';
            $dirs[] = $root.'\bin';
        }

        return $finder->find('sh', null, array_values(array_filter($dirs, is_dir(...))));
    }

    /**
     * PATH variable (under its actual name, "Path" on Windows) prefixed with $dir, so that the
     * scripts find the POSIX tools (dirname, sed, sha256sum...) shipped next to sh.
     *
     * @return array<string, string>
     */
    private static function pathWith(string $dir): array
    {
        foreach (getenv() as $name => $value) {
            if ('PATH' === strtoupper($name)) {
                return [$name => $dir.\PATH_SEPARATOR.$value];
            }
        }

        return ['PATH' => $dir];
    }

    /**
     * Code lines of a script: comments removed, continuation lines joined.
     *
     * @return list<string>
     */
    private static function logicalLines(string $script): array
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 3).'/'.$script);
        self::assertNotSame('', $source, $script.' is missing.');

        $lines = [];
        $current = '';
        foreach (preg_split('/\R/', $source) ?: [] as $raw) {
            if (preg_match('/^\s*#/', $raw)) {
                continue;
            }
            $raw = (string) preg_replace('/\s+#\s.*$/', '', $raw);
            if (str_ends_with(rtrim($raw), '\\')) {
                $current .= substr(rtrim($raw), 0, -1).' ';
                continue;
            }
            $current .= $raw;
            if ('' !== trim($current)) {
                $lines[] = trim($current);
            }
            $current = '';
        }

        return $lines;
    }

    /** @return list<string> */
    private static function simpleCommands(string $line): array
    {
        $commands = [];
        foreach (preg_split('/;;|;|&&|\|\||\||\$\(|`/', $line) ?: [] as $part) {
            $part = trim((string) preg_replace('/^(?:(?:if|then|else|elif|do|while|until|!)\s+)+/', '', trim($part)));
            if ('' !== $part) {
                $commands[] = $part;
            }
        }

        return $commands;
    }

    private static function isPureAssignment(string $command): bool
    {
        $value = '(?:"[^"]*"|\'[^\']*\'|\$\{[^}]*\}|\$\w+|[^\s"\'$;]+)+';

        return 1 === preg_match('/^(?:[A-Za-z_]\w*='.$value.'\s*)+$/', $command)
            || 1 === preg_match('/^[^()\s]+\)\s*[A-Za-z_]\w*='.$value.'\s*$/', $command);
    }

    /** @return list<string> */
    private function filesUnder(string $dir): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
