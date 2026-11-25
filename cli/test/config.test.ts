import { mkdir, readFile, stat, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import {
  configFilePath,
  maskToken,
  mcpEndpoint,
  normalizeServerUrl,
  readConfigFile,
  resolveConnection,
  resolveSettings,
  writeConfigFile,
} from '../src/config.js';
import { UsageError } from '../src/errors.js';
import { nodeFileSystem } from '../src/fs.js';
import { tempDir } from './helpers/index.js';

const TOKEN = 'tok_0123456789abcdefWXYZ';

async function writeConfig(dir: string, content: unknown): Promise<string> {
  const path = join(dir, 'kanbai', 'config.json');
  await mkdir(join(dir, 'kanbai'), { recursive: true });
  await writeFile(path, typeof content === 'string' ? content : JSON.stringify(content));

  return path;
}

describe('configFilePath', () => {
  it('uses XDG_CONFIG_HOME when set', () => {
    expect(configFilePath({ env: { XDG_CONFIG_HOME: '/xdg' }, platform: 'linux', homedir: '/home/me' })).toBe(
      join('/xdg', 'kanbai', 'config.json'),
    );
  });

  it('defaults to ~/.config outside Windows', () => {
    expect(configFilePath({ env: {}, platform: 'darwin', homedir: '/home/me' })).toBe(
      join('/home/me', '.config', 'kanbai', 'config.json'),
    );
  });

  it('uses APPDATA on Windows', () => {
    expect(configFilePath({ env: { APPDATA: 'C:\\Users\\me\\AppData\\Roaming' }, platform: 'win32', homedir: 'C:\\Users\\me' })).toBe(
      join('C:\\Users\\me\\AppData\\Roaming', 'kanbai', 'config.json'),
    );
  });
});

describe('resolveConnection', () => {
  it('prefers the option, then the environment, then the file', async () => {
    const dir = await tempDir();
    await writeConfig(dir, { url: 'https://file.example', token: 'file-token-1234' });
    const environment = (env: Record<string, string>) => ({
      env: { XDG_CONFIG_HOME: dir, ...env },
      platform: process.platform,
      homedir: dir,
    });

    expect(await resolveConnection({}, environment({}), nodeFileSystem)).toEqual({
      url: 'https://file.example',
      token: 'file-token-1234',
    });
    expect(
      await resolveConnection({}, environment({ KANBAI_URL: 'https://env.example/', KANBAI_TOKEN: 'env-token' }), nodeFileSystem),
    ).toEqual({ url: 'https://env.example', token: 'env-token' });
    expect(
      await resolveConnection(
        { url: 'https://option.example', token: 'option-token' },
        environment({ KANBAI_URL: 'https://env.example', KANBAI_TOKEN: 'env-token' }),
        nodeFileSystem,
      ),
    ).toEqual({ url: 'https://option.example', token: 'option-token' });
  });

  it('mixes sources per value and ignores blank values', async () => {
    const dir = await tempDir();
    await writeConfig(dir, { url: 'https://file.example', token: 'file-token-1234' });

    const settings = await resolveSettings(
      { url: '  ' },
      { env: { XDG_CONFIG_HOME: dir, KANBAI_TOKEN: 'env-token' }, platform: process.platform, homedir: dir },
      nodeFileSystem,
    );

    expect(settings.url).toEqual({ value: 'https://file.example', source: 'file' });
    expect(settings.token).toEqual({ value: 'env-token', source: 'env' });
  });

  it('is a usage error when the URL or the token is missing', async () => {
    const dir = await tempDir();
    const environment = { env: { XDG_CONFIG_HOME: dir }, platform: process.platform, homedir: dir };

    await expect(resolveConnection({ token: 'x' }, environment, nodeFileSystem)).rejects.toThrow(/No Kanbai server URL configured/);
    await expect(resolveConnection({ url: 'https://k.example' }, environment, nodeFileSystem)).rejects.toThrow(UsageError);
  });

  it('rejects a configuration file that is not a JSON object', async () => {
    const dir = await tempDir();
    const path = await writeConfig(dir, 'not json');

    await expect(readConfigFile(nodeFileSystem, path)).rejects.toThrow(/Invalid configuration file/);
  });
});

describe('writeConfigFile', () => {
  it('creates the directory and writes JSON', async () => {
    const dir = await tempDir();
    const path = join(dir, 'nested', 'kanbai', 'config.json');

    await writeConfigFile(nodeFileSystem, path, { url: 'https://k.example', token: TOKEN }, process.platform);

    expect(JSON.parse(await readFile(path, 'utf8'))).toEqual({ url: 'https://k.example', token: TOKEN });
    expect(await readConfigFile(nodeFileSystem, path)).toEqual({ url: 'https://k.example', token: TOKEN });
  });

  it.skipIf(process.platform === 'win32')('restricts the file to its owner (0600)', async () => {
    const dir = await tempDir();
    const path = join(dir, 'config.json');
    await writeFile(path, '{}', { mode: 0o644 });

    await writeConfigFile(nodeFileSystem, path, { token: TOKEN }, process.platform);

    expect((await stat(path)).mode & 0o777).toBe(0o600);
  });
});

describe('URL and token helpers', () => {
  it('normalizes the base URL and builds the MCP endpoint', () => {
    expect(normalizeServerUrl('https://kanbai.internal/')).toBe('https://kanbai.internal');
    expect(normalizeServerUrl('http://localhost:8000/app//')).toBe('http://localhost:8000/app');
    expect(mcpEndpoint('https://kanbai.internal/')).toBe('https://kanbai.internal/mcp');
  });

  it('refuses URLs that are not plain http(s) base URLs', () => {
    expect(() => normalizeServerUrl('kanbai.internal')).toThrow(UsageError);
    expect(() => normalizeServerUrl('ftp://kanbai.internal')).toThrow(/only http and https/);
    expect(() => normalizeServerUrl('https://user:secret@kanbai.internal')).toThrow(UsageError);
    expect(() => normalizeServerUrl('https://kanbai.internal/?token=x')).toThrow(UsageError);
  });

  it('masks the token, showing its last 4 characters only', () => {
    expect(maskToken(TOKEN)).toBe('****WXYZ');
    expect(maskToken('short')).toBe('****');
  });
});
