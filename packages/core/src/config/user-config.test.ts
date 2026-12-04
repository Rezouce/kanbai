import { spawnSync } from 'node:child_process';
import { mkdtemp, readdir, readFile, rm, utimes, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import {
  UserConfigError,
  createFileUserConfigStore,
  readUserConfig,
  resolveUserConfigPath,
  writeUserConfig,
  type UserConfig,
} from './user-config.js';

const config: UserConfig = {
  version: 1,
  repos: [
    { forge: 'github', host: 'github.com', path: 'acme/api' },
    { forge: 'gitlab', host: 'gitlab.example.com', path: 'group/sub/web' },
  ],
};

describe('resolveUserConfigPath', () => {
  it('uses KANBAI_CONFIG when it is set', () => {
    expect(
      resolveUserConfigPath({
        env: { KANBAI_CONFIG: '/etc/kanbai.json', XDG_CONFIG_HOME: '/xdg' },
        platform: 'linux',
        homeDir: '/home/ada',
      }),
    ).toBe('/etc/kanbai.json');
  });

  it('uses XDG_CONFIG_HOME, else ~/.config, on Linux and macOS', () => {
    expect(
      resolveUserConfigPath({
        env: { XDG_CONFIG_HOME: '/xdg' },
        platform: 'linux',
        homeDir: '/home/ada',
      }),
    ).toBe('/xdg/kanbai/config.json');
    expect(resolveUserConfigPath({ env: {}, platform: 'darwin', homeDir: '/Users/ada' })).toBe(
      '/Users/ada/.config/kanbai/config.json',
    );
  });

  it('ignores a relative XDG_CONFIG_HOME', () => {
    expect(
      resolveUserConfigPath({
        env: { XDG_CONFIG_HOME: 'xdg' },
        platform: 'linux',
        homeDir: '/home/ada',
      }),
    ).toBe('/home/ada/.config/kanbai/config.json');
  });

  it('uses %APPDATA% on Windows', () => {
    expect(
      resolveUserConfigPath({
        env: { APPDATA: 'C:\\Users\\ada\\AppData\\Roaming', XDG_CONFIG_HOME: '/xdg' },
        platform: 'win32',
        homeDir: 'C:\\Users\\ada',
      }),
    ).toBe('C:\\Users\\ada\\AppData\\Roaming\\kanbai\\config.json');
  });
});

describe('user configuration file', () => {
  let directory: string;

  beforeEach(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'kanbai-config-'));
  });

  afterEach(async () => {
    await rm(directory, { recursive: true, force: true });
  });

  it('reads a missing file as an empty list', async () => {
    await expect(readUserConfig(path.join(directory, 'config.json'))).resolves.toEqual({
      version: 1,
      repos: [],
    });
  });

  it('writes then reads back the configuration', async () => {
    const store = createFileUserConfigStore(path.join(directory, 'config.json'));
    await store.write(config);
    await expect(store.read()).resolves.toEqual(config);
  });

  it('keeps the display names on the repository entries of the file', async () => {
    const filePath = path.join(directory, 'config.json');
    const repo = { forge: 'github', host: 'github.com', path: 'Acme/API' } as const;
    await writeUserConfig(filePath, {
      version: 1,
      repos: [repo],
      names: { 'github.com/acme/api': 'Billing' },
    });
    expect(JSON.parse(await readFile(filePath, 'utf8'))).toEqual({
      version: 1,
      repos: [{ ...repo, name: 'Billing' }],
    });
    await expect(readUserConfig(filePath)).resolves.toEqual({
      version: 1,
      repos: [repo],
      names: { 'github.com/acme/api': 'Billing' },
    });
  });

  it('keeps the team of the user, and refuses an invalid team key', async () => {
    const filePath = path.join(directory, 'config.json');
    await writeUserConfig(filePath, { version: 1, repos: [], team: 'api' });
    expect(JSON.parse(await readFile(filePath, 'utf8'))).toEqual({
      version: 1,
      team: 'api',
      repos: [],
    });
    await expect(readUserConfig(filePath)).resolves.toEqual({ version: 1, repos: [], team: 'api' });
    await writeFile(filePath, JSON.stringify({ version: 1, team: 'API', repos: [] }));
    await expect(readUserConfig(filePath)).rejects.toThrow(/team: expected a lowercase kebab-case/);
  });

  it('creates the missing directories', async () => {
    const filePath = path.join(directory, 'nested', 'kanbai', 'config.json');
    await writeUserConfig(filePath, config);
    expect(JSON.parse(await readFile(filePath, 'utf8'))).toEqual(config);
  });

  it('replaces the file through a temporary file, leaving nothing else behind', async () => {
    const filePath = path.join(directory, 'config.json');
    await writeFile(filePath, '{"version":1,"repos":[]}');
    await writeUserConfig(filePath, config);
    expect(await readdir(directory)).toEqual(['config.json']);
    expect(JSON.parse(await readFile(filePath, 'utf8'))).toEqual(config);
  });

  it('keeps the previous file when the write fails', async () => {
    // A directory where the file should be: the rename fails.
    const filePath = path.join(directory, 'config.json');
    await writeUserConfig(path.join(filePath, 'inner.json'), config);
    const error = await writeUserConfig(filePath, config).catch((e: unknown) => e);
    expect(error).toBeInstanceOf(UserConfigError);
    expect((error as UserConfigError).filePath).toBe(filePath);
    expect(await readdir(directory)).toEqual(['config.json']);
    expect(await readdir(filePath)).toEqual(['inner.json']);
  });

  it('reports invalid JSON with the file path', async () => {
    const filePath = path.join(directory, 'config.json');
    await writeFile(filePath, '{"version": 1, "repos": [');
    const error = await readUserConfig(filePath).catch((e: unknown) => e);
    expect(error).toBeInstanceOf(UserConfigError);
    expect((error as UserConfigError).filePath).toBe(filePath);
    expect((error as UserConfigError).message).toContain(filePath);
    expect((error as UserConfigError).message).toContain('not valid JSON');
  });

  it('reports content that does not match the schema with the file path', async () => {
    const filePath = path.join(directory, 'config.json');
    await writeFile(
      filePath,
      JSON.stringify({ version: 1, repos: [{ forge: 'bitbucket', host: 'x', path: 'y' }] }),
    );
    await expect(readUserConfig(filePath)).rejects.toThrow(
      new RegExp(`${escapeRegExp(filePath)} is invalid: repos\\.0\\.forge`),
    );
  });
});

describe('configuration lock of the file store', () => {
  let directory: string;
  let filePath: string;
  let lockPath: string;

  beforeEach(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'kanbai-config-'));
    filePath = path.join(directory, 'config.json');
    lockPath = `${filePath}.lock`;
  });

  afterEach(async () => {
    await rm(directory, { recursive: true, force: true });
  });

  /** Runs an update through the store and tells when it has started. */
  function update(): { started: () => boolean; done: Promise<void> } {
    let started = false;
    const store = createFileUserConfigStore(filePath);
    if (store.exclusive === undefined) throw new Error('the file store has no exclusive');
    const done = store.exclusive(async () => {
      started = true;
      await store.write({ ...(await store.read()), team: 'api' });
    });
    return { started: () => started, done };
  }

  it('waits while another running process holds the lock, then releases it', async () => {
    // The parent of the test process runs.
    await writeFile(lockPath, `${process.ppid} other`);

    const running = update();
    await delay(150);
    expect(running.started()).toBe(false);

    await rm(lockPath);
    await running.done;
    await expect(readUserConfig(filePath)).resolves.toEqual({ version: 1, repos: [], team: 'api' });
    expect(await readdir(directory)).toEqual(['config.json']);
  });

  it('removes a lock left by a process that no longer runs', async () => {
    const stopped = spawnSync(process.execPath, ['-e', '']).pid;
    await writeFile(lockPath, `${stopped} stopped`);

    await update().done;

    await expect(readUserConfig(filePath)).resolves.toEqual({ version: 1, repos: [], team: 'api' });
    expect(await readdir(directory)).toEqual(['config.json']);
  });

  it('fails, naming the lock file, when the lock stays taken', async () => {
    const content = '{ "version": 1, "repos": [] }';
    await writeFile(filePath, content);
    await writeFile(lockPath, `${process.ppid} other`);
    const store = createFileUserConfigStore(filePath, { lockTimeoutMs: 100 });
    let ran = false;

    const update = store.exclusive?.(() => {
      ran = true;
      return Promise.resolve();
    });

    await expect(update).rejects.toThrow(UserConfigError);
    await expect(update).rejects.toThrow(lockPath);
    expect(ran).toBe(false);
    expect(await readFile(filePath, 'utf8')).toBe(content);
    expect(await readFile(lockPath, 'utf8')).toBe(`${process.ppid} other`);
  });

  it('removes a lock older than ten seconds', async () => {
    await writeFile(lockPath, `${process.ppid} stuck`);
    const longAgo = new Date(Date.now() - 60_000);
    await utimes(lockPath, longAgo, longAgo);

    await update().done;

    expect(await readdir(directory)).toEqual(['config.json']);
  });
});

it.each(['gitlab.com@evil.example', 'gitlab.com/api', 'gitlab.com?x', 'gitlab .com', ''])(
  'refuses a repository host %j that is not a host name with an optional port',
  async (host) => {
    const directory = await mkdtemp(path.join(tmpdir(), 'kanbai-config-'));
    try {
      const filePath = path.join(directory, 'config.json');
      await writeFile(
        filePath,
        JSON.stringify({ version: 1, repos: [{ forge: 'gitlab', host, path: 'acme/api' }] }),
      );
      await expect(readUserConfig(filePath)).rejects.toThrow(
        /is invalid: repos\.0\.host: expected a host name with an optional port/,
      );
      await expect(
        writeUserConfig(filePath, { version: 1, repos: [{ forge: 'gitlab', host, path: 'a/b' }] }),
      ).rejects.toThrow();
    } finally {
      await rm(directory, { recursive: true, force: true });
    }
  },
);

function escapeRegExp(text: string): string {
  return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}
