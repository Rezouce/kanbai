/*
 * Smoke test of the published package, run by `pnpm smoke` after `pnpm build`, and by CI.
 *
 * Checks the release tag rule (`scripts/release-check.js`), packs `kanbai` as `kanbai.tgz`, the one
 * file a release attaches, installs it with npm into a temporary global prefix (its dependencies
 * come from the npm registry, as for a user), then runs the installed `kanbai`: checks that it
 * ships its license and the third-party notices of the web app, then `--version`, `help agents`,
 * `serve --no-open` on a free port with the fake forge, fetching `/`, a script of the web app and
 * `/api/health`, and `serve` on the real forge with GitHub's answer replaced, for its update
 * notice. Nothing is published, and the user's configuration is left alone.
 *
 * With KANBAI_RELEASE_DIR, the tested `kanbai.tgz` is copied there: the release workflow attaches
 * that very file.
 */
import { execFile, spawn } from 'node:child_process';
import {
  access,
  copyFile,
  mkdir,
  mkdtemp,
  readFile,
  readdir,
  rename,
  rm,
  writeFile,
} from 'node:fs/promises';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { promisify } from 'node:util';
import { packageVersion, tagRefusal } from './release-check.js';

const run = promisify(execFile);
const WINDOWS = process.platform === 'win32';
const CLI_DIR = fileURLToPath(new URL('../packages/cli/', import.meta.url));
const SERVE_TIMEOUT_MS = 30_000;

async function main() {
  const version = await packageVersion();
  await access(join(CLI_DIR, 'dist', 'web', 'index.html')).catch(() => {
    fail('packages/cli/dist is not built (or has no web app): run pnpm build first.');
  });

  const work = await mkdtemp(join(tmpdir(), 'kanbai-smoke-'));
  try {
    const packDir = join(work, 'pack');
    const prefix = join(work, 'prefix');
    await mkdir(packDir);
    await mkdir(prefix);

    step(`node scripts/release-check.js check v${version}, then v999.0.0`);
    const check = fileURLToPath(new URL('./release-check.js', import.meta.url));
    await command(process.execPath, [check, 'check', `v${version}`], { cwd: work });
    const refused = await run(process.execPath, [check, 'check', 'v999.0.0']).then(
      () => null,
      (error) => error,
    );
    if (refused?.code !== 1 || !refused.stderr.includes('is not v')) {
      fail(`release-check.js did not refuse v999.0.0: ${refused?.stderr ?? 'exit 0'}`);
    }
    for (const [tag, wanted] of [
      [`${version}`, version],
      ['v1.0.0-beta.1', '1.0.0-beta.1'],
      ['v0.9007199254740993.0', '0.9007199254740993.0'],
    ]) {
      if ((await tagRefusal(tag, wanted)) === null)
        fail(`The tag ${tag} of ${wanted} is accepted.`);
    }

    step(`pnpm pack (kanbai ${version}), as kanbai.tgz`);
    await command('pnpm', ['pack', '--pack-destination', packDir], { cwd: CLI_DIR });
    const packed = await readdir(packDir);
    if (packed.join() !== `kanbai-${version}.tgz`) fail(`pnpm pack wrote: ${packed.join(', ')}.`);
    const tarball = join(packDir, 'kanbai.tgz');
    await rename(join(packDir, packed[0]), tarball);

    step('npm install --global --prefix <temp> kanbai.tgz');
    await command(
      'npm',
      ['install', '--global', '--prefix', prefix, '--no-audit', '--no-fund', tarball],
      { cwd: work },
    );
    if (process.env.KANBAI_RELEASE_DIR) {
      await mkdir(process.env.KANBAI_RELEASE_DIR, { recursive: true });
      await copyFile(tarball, join(process.env.KANBAI_RELEASE_DIR, 'kanbai.tgz'));
    }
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

    // The real forge with an empty configuration calls no forge. GitHub's answer comes from a
    // module preloaded in the installed kanbai, so nothing reaches the network.
    const realPort = await freePort();
    step(`kanbai serve --no-open --port ${realPort}, real forge, a newer release on GitHub`);
    const preload = join(work, 'github-release.mjs');
    await writeFile(preload, GITHUB_RELEASE_PRELOAD);
    const realEnv = { ...env, NODE_OPTIONS: `--import=${pathToFileURL(preload).href}` };
    delete realEnv.KANBAI_FORGE;
    const real = shellCommand(kanbai, ['serve', '--no-open', '--port', String(realPort)]);
    const realServer = spawn(real.file, real.args, {
      cwd: work,
      env: realEnv,
      shell: real.shell,
      stdio: ['ignore', 'pipe', 'pipe'],
    });
    try {
      const output = collect(realServer);
      const notice = await output.until(() => /^Install it with: .*$/m.exec(output.stderr())?.[0]);
      if (!output.stdout().includes(`running on http://127.0.0.1:${realPort}`)) {
        fail(`kanbai serve did not print its URL first:\n${output.stdout()}`);
      }
      const wanted = `A new version of KanbAI is available: 999.0.0 (you have ${version}).`;
      if (!output.stderr().includes(wanted)) fail(`Unexpected notice:\n${output.stderr()}`);
      console.log(`  ${notice}`);
    } finally {
      await stop(realServer);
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

/** Answers the update check of the installed kanbai with a release 999.0.0 that has its package. */
const GITHUB_RELEASE_PRELOAD = `
const realFetch = globalThis.fetch;
globalThis.fetch = (input, init) =>
  String(input) === 'https://api.github.com/repos/Rezouce/kanbai/releases/latest'
    ? Promise.resolve(
        Response.json({ tag_name: 'v999.0.0', assets: [{ name: 'kanbai.tgz', state: 'uploaded' }] }),
      )
    : realFetch(input, init);
`;

/** What a child prints, and `until`, which waits for `found()` to return something. */
function collect(child) {
  let stdout = '';
  let stderr = '';
  child.stdout.on('data', (chunk) => (stdout += chunk));
  child.stderr.on('data', (chunk) => (stderr += chunk));
  const until = (found) =>
    new Promise((resolve, reject) => {
      const started = Date.now();
      const poll = setInterval(() => {
        const value = found();
        if (value !== undefined) {
          clearInterval(poll);
          resolve(value);
        } else if (child.exitCode !== null || Date.now() - started > SERVE_TIMEOUT_MS) {
          clearInterval(poll);
          reject(new SmokeError(`kanbai serve gave no update notice:\n${stdout}${stderr}`));
        }
      }, 50);
    });
  return { stdout: () => stdout, stderr: () => stderr, until };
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
