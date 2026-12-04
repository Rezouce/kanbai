import { spawn } from 'node:child_process';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

// Separate `kanbai` processes on one configuration file: each one has its own services, so only
// the lock of the file keeps one from overwriting the change of another.
const packageDir = fileURLToPath(new URL('..', import.meta.url));
const bin = fileURLToPath(new URL('./bin.ts', import.meta.url));

const REPOS = ['acme/api', 'acme/web', 'acme/ops', 'acme/docs', 'acme/infra'];

let dir: string;

beforeEach(async () => {
  dir = await mkdtemp(join(tmpdir(), 'kanbai-processes-'));
  await writeFile(join(dir, 'seed.json'), JSON.stringify({ repos: [] }));
  await writeFile(
    join(dir, 'config.json'),
    JSON.stringify({
      version: 1,
      repos: REPOS.map((path) => ({ forge: 'github', host: 'github.com', path })),
    }),
  );
});

afterEach(async () => {
  await rm(dir, { recursive: true, force: true });
});

/** Runs `kanbai <args> --json` in a process of its own, on the fake forge. */
function kanbai(args: readonly string[]): Promise<{ code: number | null; output: string }> {
  return new Promise((resolve, reject) => {
    const child = spawn(
      process.execPath,
      ['--import', 'tsx', '--conditions=@kanbai/source', bin, ...args, '--json'],
      {
        cwd: packageDir,
        env: {
          ...process.env,
          KANBAI_FORGE: 'fake',
          KANBAI_FAKE_SEED: join(dir, 'seed.json'),
          KANBAI_CONFIG: join(dir, 'config.json'),
        },
      },
    );
    let output = '';
    child.stdout.on('data', (chunk: Buffer) => (output += chunk.toString()));
    child.stderr.on('data', (chunk: Buffer) => (output += chunk.toString()));
    child.on('error', reject);
    child.on('close', (code) => resolve({ code, output }));
  });
}

describe('kanbai commands run at the same time', () => {
  it('keep every change to the configuration', { timeout: 60_000 }, async () => {
    const results = await Promise.all([
      ...REPOS.map((path, index) => kanbai(['repo', 'rename', path, `Repo ${index}`])),
      kanbai(['team', 'api']),
    ]);

    for (const result of results) {
      expect(result.code, result.output).toBe(0);
    }
    expect(JSON.parse(await readFile(join(dir, 'config.json'), 'utf8'))).toEqual({
      version: 1,
      team: 'api',
      repos: REPOS.map((path, index) => ({
        forge: 'github',
        host: 'github.com',
        path,
        name: `Repo ${index}`,
      })),
    });
  });
});
