import { readFile } from 'node:fs/promises';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { runCli, tempDir } from '../helpers/index.js';

const TOKEN = 'tok_0123456789abcdefWXYZ';

describe('kanbai config', () => {
  it('set writes the URL and the token, and never prints the token', async () => {
    const dir = await tempDir();
    const env = { XDG_CONFIG_HOME: dir };

    const result = await runCli(['config', 'set', '--url', 'https://kanbai.internal/', '--token', TOKEN], { env });

    expect(result.code).toBe(0);
    expect(result.stderr).toBe('');
    expect(result.stdout).toContain(join(dir, 'kanbai', 'config.json'));
    expect(result.stdout).toContain('****WXYZ');
    expect(result.stdout).not.toContain(TOKEN);
    expect(JSON.parse(await readFile(join(dir, 'kanbai', 'config.json'), 'utf8'))).toEqual({
      url: 'https://kanbai.internal',
      token: TOKEN,
    });
  });

  it('set keeps the other value when only one is given', async () => {
    const dir = await tempDir();
    const env = { XDG_CONFIG_HOME: dir };
    await runCli(['config', 'set', '--url', 'https://kanbai.internal', '--token', TOKEN], { env });

    const result = await runCli(['config', 'set', '--url', 'https://other.internal'], { env });

    expect(result.code).toBe(0);
    expect(JSON.parse(await readFile(join(dir, 'kanbai', 'config.json'), 'utf8'))).toEqual({
      url: 'https://other.internal',
      token: TOKEN,
    });
  });

  it('set without any value or with an invalid URL is a usage error', async () => {
    const dir = await tempDir();

    expect((await runCli(['config', 'set'], { env: { XDG_CONFIG_HOME: dir } })).code).toBe(2);
    const invalid = await runCli(['config', 'set', '--url', 'not a url'], { env: { XDG_CONFIG_HOME: dir } });
    expect(invalid.code).toBe(2);
    expect(invalid.stderr).toMatch(/Invalid server URL/);
  });

  it('show prints the URL and the masked token with their source', async () => {
    const dir = await tempDir();
    await runCli(['config', 'set', '--url', 'https://kanbai.internal', '--token', TOKEN], { env: { XDG_CONFIG_HOME: dir } });

    const result = await runCli(['config', 'show'], { env: { XDG_CONFIG_HOME: dir, KANBAI_URL: 'https://env.internal' } });

    expect(result.code).toBe(0);
    expect(result.stdout).toContain('URL:   https://env.internal (from environment)');
    expect(result.stdout).toContain('Token: ****WXYZ (from configuration file)');
    expect(result.stdout).not.toContain(TOKEN);
  });

  it('show --json prints the settings as JSON with the token masked', async () => {
    const dir = await tempDir();

    const result = await runCli(['config', 'show', '--json', '--token', TOKEN], { env: { XDG_CONFIG_HOME: dir } });

    expect(result.code).toBe(0);
    expect(JSON.parse(result.stdout)).toEqual({
      configFile: join(dir, 'kanbai', 'config.json'),
      url: null,
      urlSource: null,
      token: '****WXYZ',
      tokenSource: 'option',
    });
    expect(result.stdout).not.toContain(TOKEN);
  });

  it('show with nothing configured says so, code 0', async () => {
    const dir = await tempDir();

    const result = await runCli(['config', 'show'], { env: { XDG_CONFIG_HOME: dir } });

    expect(result.code).toBe(0);
    expect(result.stdout).toContain('URL:   (not set)');
    expect(result.stdout).toContain('Token: (not set)');
  });
});
