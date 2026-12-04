import { mkdtemp, readdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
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
