/*
 * Smoke test of the published package and of the release scripts, run by `pnpm smoke` after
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
    await checkPublish(work);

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
    const newer = `${Number(/^\d+/.exec(version)?.[0] ?? 0) + 1}.0.0`;
    step(`kanbai serve --no-open, real forge, release ${newer} on GitHub`);
    const preload = join(work, 'github-release.mjs');
    await writeFile(preload, githubReleasePreload(newer));
    const realEnv = { ...env, NODE_OPTIONS: `--import=${pathToFileURL(preload).href}` };
    delete realEnv.KANBAI_FORGE;
    await withServer(kanbai, work, realEnv, async ({ output }) => {
      const notice = await output.until(() => /^Install it with: .*$/m.exec(output.stderr())?.[0]);
      const wanted = `A new version of KanbAI is available: ${newer} (you have ${version}).`;
      if (!output.stderr().includes(wanted)) fail(`Unexpected notice:\n${output.stderr()}`);
      console.log(`  ${notice}`);
    });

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

/** `scripts/release-check.js`: the package's own tag passes (a stable version), another fails. */
async function checkReleaseTag(version, work) {
  const check = join(SCRIPTS_DIR, 'release-check.js');
  const wrong = `v${version}.1`;
  if (parseReleaseVersion(version) !== null) {
    step(`node scripts/release-check.js check v${version}`);
    await command(process.execPath, [check, 'check', `v${version}`], { cwd: work });
  }
  step(`node scripts/release-check.js check ${wrong}: refused`);
  const refused = await run(process.execPath, [check, 'check', wrong]).then(
    () => null,
    (error) => error,
  );
  if (refused?.code !== 1 || !refused.stderr.includes(`The tag ${wrong} is not v${version}`)) {
    fail(`release-check.js did not refuse ${wrong}: ${refused?.stderr ?? 'exit 0'}`);
  }
}

/** `scripts/publish-release.js` against a fake `gh`, in the cases a release run meets. */
async function checkPublish(work) {
  const fakeGh = join(work, 'fake-gh.mjs');
  await writeFile(fakeGh, FAKE_GH);
  const file = join(work, 'kanbai.tgz');
  await writeFile(file, 'package');
  const publish = async (name, tag, commit, state) => {
    const statePath = join(work, `gh-${name}.json`);
    await writeFile(statePath, JSON.stringify({ calls: [], ...state }));
    const result = await run(
      process.execPath,
      [join(SCRIPTS_DIR, 'publish-release.js'), tag, file, commit],
      { env: { ...process.env, KANBAI_GH: fakeGh, FAKE_GH_STATE: statePath } },
    ).then(
      () => 0,
      (error) => error.code,
    );
    const { calls, releases } = JSON.parse(await readFile(statePath, 'utf8'));
    return { code: result, calls: calls.map((call) => call.join(' ')), releases };
  };
  const tags = { 'v1.0.0': { type: 'tag', sha: 'annotated' } };
  const objects = { annotated: 'tested' };
  const published = (tagName) => ({ tagName, isDraft: false, assets: [] });

  step('publish-release.js: a new release becomes the latest one');
  const fresh = await publish('fresh', 'v1.0.0', 'tested', {
    tags,
    objects,
    releases: [published('v0.9.0')],
  });
  const release = fresh.releases.find((entry) => entry.tagName === 'v1.0.0');
  if (fresh.code !== 0 || release?.isDraft !== false || release.latest !== true) {
    fail(
      `publish-release.js did not publish v1.0.0 as the latest release:\n${fresh.calls.join('\n')}`,
    );
  }
  if (
    !fresh.calls.some(
      (call) => call.startsWith('release create v1.0.0') && call.includes('--draft'),
    )
  ) {
    fail(`publish-release.js did not start from a draft:\n${fresh.calls.join('\n')}`);
  }

  step('publish-release.js: a re-run reuses its draft and leaves "Latest" to a newer release');
  const late = await publish('late', 'v1.0.0', 'tested', {
    tags,
    objects,
    releases: [
      published('v2.0.0'),
      { tagName: 'v1.0.0', isDraft: true, assets: [{ name: 'kanbai.tgz', state: 'starter' }] },
    ],
  });
  const reused = late.releases.filter((entry) => entry.tagName === 'v1.0.0');
  if (late.code !== 0 || reused.length !== 1 || reused[0].isDraft || reused[0].latest !== false) {
    fail(`publish-release.js mishandled the re-run:\n${late.calls.join('\n')}`);
  }

  for (const [name, state, why] of [
    [
      'moved',
      { tags: { 'v1.0.0': { type: 'commit', sha: 'other' } } },
      'a tag moved since the tests',
    ],
    ['failed-upload', { tags, objects, upload: 'starter' }, 'a package that failed to upload'],
  ]) {
    step(`publish-release.js: refuses ${why}`);
    const refused = await publish(name, 'v1.0.0', 'tested', { releases: [], ...state });
    if (refused.code !== 1 || refused.releases.some((entry) => !entry.isDraft)) {
      fail(`publish-release.js published despite ${why}:\n${refused.calls.join('\n')}`);
    }
  }
}

/** The `gh` commands `publish-release.js` runs, on a release state kept in FAKE_GH_STATE. */
const FAKE_GH = `
import { readFileSync, writeFileSync } from 'node:fs';
import { basename } from 'node:path';
const path = process.env.FAKE_GH_STATE;
const state = JSON.parse(readFileSync(path, 'utf8'));
const args = process.argv.slice(2);
state.calls.push(args);
const save = () => writeFileSync(path, JSON.stringify(state));
const find = (tag) => state.releases.find((release) => release.tagName === tag);
const [group, action, target, file] = args;
let out;
if (group === 'api') {
  const ref = /git\\/ref\\/tags\\/(.+)$/.exec(action);
  const tag = /git\\/tags\\/(.+)$/.exec(action);
  out = ref ? { object: state.tags[ref[1]] } : { object: { type: 'commit', sha: state.objects[tag[1]] } };
} else if (action === 'list') {
  const drafts = !args.includes('--exclude-drafts');
  out = state.releases.filter((release) => drafts || !release.isDraft);
} else if (action === 'create') {
  state.releases.push({
    tagName: target,
    isDraft: args.includes('--draft'),
    assets: [{ name: basename(file), state: state.upload ?? 'uploaded' }],
  });
} else if (action === 'upload') {
  find(target).assets = [{ name: basename(file), state: state.upload ?? 'uploaded' }];
} else if (action === 'view') {
  out = { assets: find(target).assets };
} else if (action === 'edit') {
  const release = find(target);
  if (args.includes('--draft=false')) release.isDraft = false;
  release.latest = args.includes('--latest');
} else {
  console.error('fake gh: unexpected ' + args.join(' '));
  process.exit(2);
}
save();
if (out !== undefined) console.log(JSON.stringify(out));
`;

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
  if (!WINDOWS || file === process.execPath) return { file, args, shell: false };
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
 * `pnpm` or `npm` as Node and the tool's JavaScript entry, with no shell, so that no path is
 * read by cmd.exe on Windows (where `%NAME%` is expanded even inside quotes). Falls back on the
 * command name when the entry is not found.
 */
function tool(name, args) {
  const entry =
    name === 'pnpm'
      ? process.env.npm_execpath
      : join(dirname(process.execPath), 'node_modules', 'npm', 'bin', 'npm-cli.js');
  if (
    entry !== undefined &&
    /\.c?js$/.test(entry) &&
    existsSync(entry) &&
    (name !== 'pnpm' || /pnpm/.test(entry))
  ) {
    return [process.execPath, [entry, ...args]];
  }
  return [name, args];
}

/** Starts the installed `kanbai serve --no-open` on a free port, runs `check`, then stops it. */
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
    await check({ url, output });
  } finally {
    await stop(child);
  }
}

/** Answers the update check of the installed kanbai with a release `version` that has its package. */
function githubReleasePreload(version) {
  return `
const realFetch = globalThis.fetch;
globalThis.fetch = (input, init) =>
  String(input) === 'https://api.github.com/repos/Rezouce/kanbai/releases/latest'
    ? Promise.resolve(
        Response.json({ tag_name: 'v${version}', assets: [{ name: 'kanbai.tgz', state: 'uploaded' }] }),
      )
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
