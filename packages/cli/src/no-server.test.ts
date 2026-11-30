import { mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { DEFAULT_REPO_RULES_YAML } from '@kanbai/core';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { runCli } from './index.js';

// Every command but `kanbai serve` calls the services directly: loading the server fails here.
vi.mock('@kanbai/server', () => {
  throw new Error('@kanbai/server was loaded by a command other than kanbai serve.');
});

let dir: string;

beforeEach(async () => {
  dir = await mkdtemp(join(tmpdir(), 'kanbai-no-server-'));
  await writeFile(
    join(dir, 'seed.json'),
    JSON.stringify({
      repos: [{ path: 'acme/api', files: { '.kanbai.yaml': DEFAULT_REPO_RULES_YAML } }],
    }),
  );
  await writeFile(join(dir, 'config.json'), JSON.stringify({ version: 1, repos: [] }));
});

afterEach(async () => {
  await rm(dir, { recursive: true, force: true });
});

describe('the kanbai commands', () => {
  it('follow a repository, create a task and read the sprints without the server', async () => {
    const env = {
      KANBAI_FORGE: 'fake',
      KANBAI_FAKE_SEED: join(dir, 'seed.json'),
      KANBAI_CONFIG: join(dir, 'config.json'),
    };
    let stderr = '';
    const run = (argv: string[]) =>
      runCli([...argv, '--json'], {
        stdout: () => undefined,
        stderr: (text) => (stderr += text),
        env,
        cwd: dir,
      });

    expect(await run(['repo', 'add', 'https://github.com/acme/api'])).toBe(0);
    expect(await run(['create', '--repo', 'acme/api', '--title', 'T', '--type', 'bugfix'])).toBe(0);
    expect(await run(['sprint', 'list'])).toBe(0);
    expect(stderr).toBe('');
  });
});
