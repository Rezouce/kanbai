/*
 * Smoke test of the published package and of the tag check, run by `pnpm smoke` after
 * `pnpm build`, and by CI. Nothing is published, nothing reaches GitHub, and the user's
 * configuration is left alone. The installed package's dependencies come from the npm registry,
 * as for a user.
 *
 * With KANBAI_RELEASE_DIR, the `kanbai.tgz` that passed every check is copied there: the release
 * workflow attaches that very file.
 */
import { execFile, spawn } from 'node:child_process';
import { existsSync } from 'node:fs';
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
import { dirname, join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { promisify } from 'node:util';
import { parseReleaseVersion, readVersion } from '../packages/cli/src/version.ts';

const run = promisify(execFile);
const WINDOWS = process.platform === 'win32';
const CLI_DIR = fileURLToPath(new URL('../packages/cli/', import.meta.url));
const SCRIPTS_DIR = fileURLToPath(new URL('./', import.meta.url));
const SERVE_TIMEOUT_MS = 30_000;

async function main() {
  const version = readVersion();
  await access(join(CLI_DIR, 'dist', 'web', 'index.html')).catch(() => {
    fail('packages/cli/dist is not built (or has no web app): run pnpm build first.');
  });

  const work = await mkdtemp(join(tmpdir(), 'kanbai-smoke-'));
  try {
    const packDir = join(work, 'pack');
    const prefix = join(work, 'prefix');
    await mkdir(packDir);
    await mkdir(prefix);

    await checkReleaseTag(version, work);

    step(`pnpm pack (kanbai ${version}), as kanbai.tgz`);
    await command(...tool('pnpm', ['pack', '--pack-destination', packDir]), { cwd: CLI_DIR });
    const packed = await readdir(packDir);
    if (packed.join() !== `kanbai-${version}.tgz`) fail(`pnpm pack wrote: ${packed.join(', ')}.`);
    const tarball = join(packDir, 'kanbai.tgz');
    await rename(join(packDir, packed[0]), tarball);

    step('npm install --global --prefix <temp> kanbai.tgz');
    await command(
      ...tool('npm', [
        'install',
        '--global',
        '--prefix',
        prefix,
        '--no-audit',
        '--no-fund',
        tarball,
      ]),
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

    step('kanbai serve --no-open, fake forge');
    await withServer(kanbai, work, env, async ({ url }) => {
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
    });

    // The real forge with an empty configuration calls no forge. GitHub's answer comes from a
    // module preloaded in the installed kanbai, so nothing reaches the network.
    const running = parseReleaseVersion(version);
    const newer = running === null ? '1.0.0' : newerThan(running);
    const realEnv = async (name, answer, delayMs) => {
      const preload = join(work, `${name}.mjs`);
      await writeFile(preload, githubReleasePreload(answer, delayMs));
      const real = { ...env, NODE_OPTIONS: `--import=${pathToFileURL(preload).href}` };
      delete real.KANBAI_FORGE;
      return real;
    };
    if (newer === null) {
      step(`kanbai serve --no-open, real forge: no stable version is above ${version}`);
    } else {
      step(`kanbai serve --no-open, real forge, release ${newer} on GitHub`);
      await withServer(kanbai, work, await realEnv('newer', newer, 0), async ({ output }) => {
        if (running === null) {
          // A pre-release is not compared: no notice comes.
          await new Promise((resolve) => setTimeout(resolve, 500));
          if (output.stderr() !== '') fail(`Unexpected notice:\n${output.stderr()}`);
          console.log(`  ${version} is a pre-release: no notice.`);
          return;
        }
        const notice = await output.until(
          () => /^Install it with: .*$/m.exec(output.stderr())?.[0],
        );
        const wanted = `A new version of KanbAI is available: ${newer} (you have ${version}).`;
        if (!output.stderr().includes(wanted)) fail(`Unexpected notice:\n${output.stderr()}`);
        console.log(`  ${notice}`);
      });

      step('kanbai serve --no-open, real forge, stderr closed before GitHub answers');
      const slow = await realEnv('slow', newer, 1000);
      await withServer(kanbai, work, slow, async ({ url, child }) => {
        child.stderr.destroy();
        await new Promise((resolve) => setTimeout(resolve, 2000));
        if (child.exitCode !== null) fail(`kanbai serve stopped with code ${child.exitCode}.`);
        const health = JSON.parse(await get(`${url}/api/health`));
        if (health.ok !== true) fail(`GET /api/health returned ${JSON.stringify(health)}.`);
        console.log(`  ${url} still serves.`);
      });
    }

    if (process.env.KANBAI_RELEASE_DIR) {
      await mkdir(process.env.KANBAI_RELEASE_DIR, { recursive: true });
      await copyFile(tarball, join(process.env.KANBAI_RELEASE_DIR, 'kanbai.tgz'));
      console.log(`\n  kanbai.tgz copied to ${process.env.KANBAI_RELEASE_DIR}.`);
    }
    step('Smoke test passed.');
  } finally {
    await rm(work, { recursive: true, force: true, maxRetries: 5 });
  }
}

async function checkReleaseTag(version, work) {
  const check = join(SCRIPTS_DIR, 'release-check.js');
  const stable = parseReleaseVersion(version) !== null;
  const refusals = stable
    ? [[`v${version}.1`, `The tag v${version}.1 is not v${version}`]]
    : [[`v${version}`, `The package version ${version} is not x.y.z`]];
  if (stable) {
    step(`node scripts/release-check.js check v${version}`);
    await command(process.execPath, [check, 'check', `v${version}`], { cwd: work });
  }
  for (const [tag, reason] of refusals) {
    step(`node scripts/release-check.js check ${tag}: refused`);
    const refused = await run(process.execPath, [check, 'check', tag]).then(
      () => null,
      (error) => error,
    );
    if (refused?.code !== 1 || !refused.stderr.includes(reason)) {
      fail(`release-check.js did not refuse ${tag}: ${refused?.stderr ?? 'exit 0'}`);
    }
  }
}

/** A stable version above `[major, minor, patch]`, or null when every number is at its limit. */
function newerThan([major, minor, patch]) {
  if (Number.isSafeInteger(major + 1)) return `${major + 1}.0.0`;
  if (Number.isSafeInteger(minor + 1)) return `${major}.${minor + 1}.0`;
  if (Number.isSafeInteger(patch + 1)) return `${major}.${minor}.${patch + 1}`;
  return null;
}

function step(text) {
  console.log(`\n> ${text}`);
}

/** Throws: the `finally` blocks stop the server and remove the temporary directory. */
function fail(message) {
  throw new SmokeError(message);
}

/** Runs a command to completion and returns its stdout. */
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
 * What `execFile` / `spawn` run. On Windows, a `.cmd` file (the installed `kanbai`, or `pnpm` and
 * `npm` when `tool` finds no entry) only runs in a shell: the command line is then quoted here.
 */
function shellCommand(file, args) {
  if (!WINDOWS || file === process.execPath || /\.exe$/i.test(file))
    return { file, args, shell: false };
  // Quoted only when needed: a quoted bare name (`"pnpm"`) breaks the `%~dp0` of its shim.
  const quote = (part) => (/^[\w.:/-]+$/.test(part) ? part : `"${part}"`);
  const line = [file, ...args].map(quote).join(' ');
  return { file: line, args: [], shell: true };
}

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

/**
 * `pnpm` or `npm` with no shell, so that no path is read by cmd.exe on Windows (where `%NAME%`
 * is expanded even inside quotes): Node and the tool's JavaScript entry, or pnpm's own
 * executable (`pnpm-native.exe`). Falls back on the command name when neither is found.
 */
function tool(name, args) {
  const entry =
    name === 'pnpm'
      ? process.env.npm_execpath
      : join(dirname(process.execPath), 'node_modules', 'npm', 'bin', 'npm-cli.js');
  if (entry === undefined || !existsSync(entry) || (name === 'pnpm' && !/pnpm/i.test(entry))) {
    return [name, args];
  }
  if (/\.c?js$/.test(entry)) return [process.execPath, [entry, ...args]];
  if (/\.exe$/i.test(entry)) return [entry, args];
  return [name, args];
}

async function withServer(kanbai, cwd, env, check) {
  const port = await freePort();
  const serve = shellCommand(kanbai, ['serve', '--no-open', '--port', String(port)]);
  const child = spawn(serve.file, serve.args, {
    cwd,
    env,
    shell: serve.shell,
    stdio: ['ignore', 'pipe', 'pipe'],
  });
  try {
    const output = collect(child);
    const url = await output.until(() => /running on (http:\/\/\S+)/.exec(output.stdout())?.[1]);
    if (url !== `http://127.0.0.1:${port}`) fail(`kanbai serve printed ${url}.`);
    await check({ url, output, child });
  } finally {
    await stop(child);
  }
}

/** Answers the update check of the installed kanbai, after `delayMs`, with a release `version` that has its package. */
function githubReleasePreload(version, delayMs) {
  return `
const realFetch = globalThis.fetch;
const release = { tag_name: 'v${version}', assets: [{ name: 'kanbai.tgz', state: 'uploaded' }] };
globalThis.fetch = (input, init) =>
  String(input) === 'https://api.github.com/repos/Rezouce/kanbai/releases/latest'
    ? new Promise((resolve) => setTimeout(() => resolve(Response.json(release)), ${delayMs}))
    : realFetch(input, init);
`;
}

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
          reject(
            new SmokeError(`kanbai serve did not print what was expected:\n${stdout}${stderr}`),
          );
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
