/*
 * Smoke test of the published package, run by `pnpm smoke` after `pnpm build`, and by CI.
 *
 * Checks the tag rule of the release workflow, makes the release files as it does
 * (`scripts/release-assets.js`: `pnpm pack`, then the copy `kanbai.tgz`), installs `kanbai.tgz`, the
 * file the README installs, with npm into a temporary global prefix (its dependencies come from
 * the npm registry, as for a user), then runs the installed `kanbai`:
 * checks that it ships its license and the third-party notices of the web app, then
 * `--version`, `help agents`, and `serve --no-open` on a free port with the fake forge, fetching `/`, a script of
 * the web app and `/api/health`. Nothing is published, and the user's configuration is left alone.
 */
import { execFile, spawn } from 'node:child_process';
import { access, mkdir, mkdtemp, readFile, readdir, rm } from 'node:fs/promises';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { packRelease, tagRefusal } from './release-assets.js';

const run = promisify(execFile);
const WINDOWS = process.platform === 'win32';
const CLI_DIR = fileURLToPath(new URL('../packages/cli/', import.meta.url));
const SERVE_TIMEOUT_MS = 30_000;

async function main() {
  const { version } = JSON.parse(await readFile(join(CLI_DIR, 'package.json'), 'utf8'));
  await access(join(CLI_DIR, 'dist', 'web', 'index.html')).catch(() => {
    fail('packages/cli/dist is not built (or has no web app): run pnpm build first.');
  });

  const work = await mkdtemp(join(tmpdir(), 'kanbai-smoke-'));
  try {
    const packDir = join(work, 'pack');
    const prefix = join(work, 'prefix');
    await mkdir(packDir);
    await mkdir(prefix);

    step('release tag rule');
    if (tagRefusal(`v${version}`, version) !== null) fail(`The tag v${version} is refused.`);
    for (const [tag, wanted] of [
      ['v999.0.0', version],
      [`${version}`, version],
      ['v1.0.0-beta.1', '1.0.0-beta.1'],
    ]) {
      if (tagRefusal(tag, wanted) === null) fail(`The tag ${tag} of ${wanted} is accepted.`);
    }

    step(`release files (kanbai ${version})`);
    const files = await packRelease(version, packDir).catch((error) => fail(error.message));
    const tarballs = (await readdir(packDir)).sort();
    const expected = ['kanbai.tgz', `kanbai-${version}.tgz`].sort();
    if (tarballs.join() !== expected.join()) fail(`Release files: ${tarballs.join(', ')}.`);
    const [versioned, latest] = await Promise.all([
      readFile(files.versioned),
      readFile(files.latest),
    ]);
    if (!versioned.equals(latest)) fail('kanbai.tgz is not a copy of the versioned tarball.');
    const tarball = files.latest;

    step('npm install --global --prefix <temp> kanbai.tgz');
    await command(
      'npm',
      ['install', '--global', '--prefix', prefix, '--no-audit', '--no-fund', tarball],
      { cwd: work },
    );
    // npm links global bins in `<prefix>/bin` on POSIX, in `<prefix>` itself on Windows.
    const kanbai = WINDOWS ? join(prefix, 'kanbai.cmd') : join(prefix, 'bin', 'kanbai');

    step('license files in the installed package');
    const installed = WINDOWS
      ? join(prefix, 'node_modules', 'kanbai')
      : join(prefix, 'lib', 'node_modules', 'kanbai');
    const license = await readFile(join(installed, 'LICENSE'), 'utf8').catch(() => '');
    if (!license.startsWith('MIT License')) fail('The package does not ship the MIT LICENSE.');
    const notices = await readFile(
      join(installed, 'dist', 'web', 'THIRD-PARTY-LICENSES.md'),
      'utf8',
    ).catch(() => '');
    if (!notices.includes('## @vue/runtime-core')) {
      fail('The package does not ship the licenses of the libraries bundled in the web app.');
    }

    const env = {
      ...process.env,
      KANBAI_FORGE: 'fake',
      KANBAI_CONFIG: join(work, 'config.json'),
    };
    delete env.KANBAI_FAKE_SEED;

    step('kanbai --version');
    const printed = (await command(kanbai, ['--version'], { cwd: work, env })).trim();
    if (printed !== version) fail(`kanbai --version printed "${printed}", expected "${version}".`);

    step('kanbai help agents');
    const guide = await command(kanbai, ['help', 'agents'], { cwd: work, env });
    if (!guide.startsWith('# KanbAI agent guide')) {
      fail(`kanbai help agents did not print the agent guide:
${guide}`);
    }

    const port = await freePort();
    step(`kanbai serve --no-open --port ${port}`);
    const serve = shellCommand(kanbai, ['serve', '--no-open', '--port', String(port)]);
    const server = spawn(serve.file, serve.args, {
      cwd: work,
      env,
      shell: serve.shell,
      stdio: ['ignore', 'pipe', 'pipe'],
    });
    try {
      const url = await serverUrl(server);
      if (url !== `http://127.0.0.1:${port}`) fail(`kanbai serve printed ${url}.`);

      const page = await get(`${url}/`);
      if (!page.includes('<div id="app">')) fail(`GET / did not return the web app:\n${page}`);
      const script = /<script[^>]+src="([^"]+)"/.exec(page)?.[1];
      if (script === undefined) fail('The web app page has no script.');
      await get(new URL(script, `${url}/`).href);

      const health = JSON.parse(await get(`${url}/api/health`));
      if (health.ok !== true || health.mode !== 'fake') {
        fail(`GET /api/health returned ${JSON.stringify(health)}.`);
      }
      console.log(`  ${url} serves the web app and the API.`);
    } finally {
      await stop(server);
    }

    step('Smoke test passed.');
  } finally {
    await rm(work, { recursive: true, force: true, maxRetries: 5 });
  }
}

function step(text) {
  console.log(`\n> ${text}`);
}

/** Throws: the `finally` blocks stop the server and remove the temporary directory. */
function fail(message) {
  throw new SmokeError(message);
}

/** Runs a command to completion and returns its stdout. `.cmd` files need a shell on Windows. */
async function command(file, args, options) {
  try {
    const shell = shellCommand(file, args);
    const { stdout } = await run(shell.file, shell.args, {
      ...options,
      shell: shell.shell,
      maxBuffer: 16 * 1024 * 1024,
    });
    return stdout;
  } catch (error) {
    fail(
      `${file} ${args.join(' ')} failed:\n${error.stdout ?? ''}${error.stderr ?? error.message}`,
    );
  }
}

/**
 * What `execFile` / `spawn` run. On Windows, `pnpm`, `npm` and the installed
 * `kanbai` are `.cmd` files, which only a shell runs: the command line is then quoted here.
 */
function shellCommand(file, args) {
  if (!WINDOWS) return { file, args, shell: false };
  // Quoted only when needed: a quoted bare name (`"pnpm"`) breaks the `%~dp0` of its shim.
  const quote = (part) => (/^[\w.:/-]+$/.test(part) ? part : `"${part}"`);
  const line = [file, ...args].map(quote).join(' ');
  return { file: line, args: [], shell: true };
}

/** A port nothing listens on, from the system. */
function freePort() {
  return new Promise((resolve, reject) => {
    const probe = createServer();
    probe.once('error', reject);
    probe.listen(0, '127.0.0.1', () => {
      const { port } = probe.address();
      probe.close(() => resolve(port));
    });
  });
}

/** The URL `kanbai serve` prints once it listens. */
function serverUrl(child) {
  return new Promise((resolve, reject) => {
    let stdout = '';
    let stderr = '';
    const timer = setTimeout(
      () => reject(new SmokeError(`kanbai serve did not start:\n${stdout}${stderr}`)),
      SERVE_TIMEOUT_MS,
    );
    child.stderr.on('data', (chunk) => (stderr += chunk));
    child.stdout.on('data', (chunk) => {
      stdout += chunk;
      const url = /running on (http:\/\/\S+)/.exec(stdout)?.[1];
      if (url !== undefined) {
        clearTimeout(timer);
        resolve(url);
      }
    });
    child.once('exit', (code) => {
      clearTimeout(timer);
      reject(new SmokeError(`kanbai serve exited with ${code}:\n${stdout}${stderr}`));
    });
  });
}

async function get(url) {
  const response = await fetch(url);
  const body = await response.text();
  if (!response.ok) fail(`GET ${url} answered ${response.status}:\n${body}`);
  return body;
}

/** Stops the server, with its process tree on Windows (the shell runs `kanbai.cmd`, then Node). */
async function stop(child) {
  if (child.exitCode !== null || child.signalCode !== null) return;
  const exited = new Promise((resolve) => child.once('exit', resolve));
  if (WINDOWS) {
    await run('taskkill', ['/pid', String(child.pid), '/t', '/f']).catch(() => undefined);
  } else {
    child.kill('SIGTERM');
  }
  await exited;
}

class SmokeError extends Error {}

try {
  await main();
} catch (error) {
  const message = error instanceof SmokeError ? error.message : error.stack;
  console.error(`\nSmoke test failed: ${message}`);
  process.exitCode = 1;
}
