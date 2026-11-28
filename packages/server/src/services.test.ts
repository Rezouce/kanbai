import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { DEFAULT_REPO_RULES_YAML } from '@kanbai/core';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { createServices } from './services.js';

describe('createServices', () => {
  let dir: string;
  beforeEach(async () => {
    dir = await mkdtemp(path.join(tmpdir(), 'kanbai-services-'));
  });
  afterEach(async () => {
    await rm(dir, { recursive: true, force: true });
  });

  async function writeSeed(seed: unknown): Promise<string> {
    const file = path.join(dir, 'seed.json');
    await writeFile(file, JSON.stringify(seed));
    return file;
  }

  it('follows a repository of the seed in fake mode, and saves it in the configuration file', async () => {
    const seedFile = await writeSeed({
      forge: 'gitlab',
      host: 'gitlab.example.com',
      repos: [{ path: 'group/web', files: { '.kanbai.yaml': DEFAULT_REPO_RULES_YAML } }],
    });
    const configFile = path.join(dir, 'config.json');
    const services = await createServices({
      forge: 'fake',
      seedFile,
      env: { KANBAI_CONFIG: configFile },
    });
    expect(services.mode).toBe('fake');

    const followed = await services.repositories.follow({
      host: 'gitlab.example.com',
      forge: 'gitlab',
      path: 'group/web',
    });
    expect(followed.ok).toBe(true);
    expect(JSON.parse(await readFile(configFile, 'utf8'))).toEqual({
      version: 1,
      repos: [{ forge: 'gitlab', host: 'gitlab.example.com', path: 'group/web' }],
    });
  });

  it('reads the seed file from KANBAI_FAKE_SEED', async () => {
    const seedFile = await writeSeed({
      currentUser: { login: 'alice', name: null, avatarUrl: '' },
    });
    const services = await createServices({
      forge: 'fake',
      env: { KANBAI_FAKE_SEED: seedFile, KANBAI_CONFIG: path.join(dir, 'config.json') },
    });
    const user = await services.forgeProvider('github', 'github.com').getCurrentUser();
    expect(user.login).toBe('alice');
  });

  it('answers "not found" for a repository on a host the seed does not serve', async () => {
    const services = await createServices({
      forge: 'fake',
      env: { KANBAI_CONFIG: path.join(dir, 'config.json') },
    });
    const followed = await services.repositories.follow({
      host: 'gitlab.com',
      path: 'group/web',
    });
    expect(followed).toMatchObject({ ok: false, code: 'repo-not-found' });
  });

  it('fails with the file name when the seed is invalid', async () => {
    const seedFile = await writeSeed({ repos: 'none' });
    await expect(createServices({ forge: 'fake', seedFile, env: {} })).rejects.toThrow(seedFile);
  });

  it('gives the real GitHub and GitLab clients in real mode, without reaching the forge', async () => {
    const services = await createServices({
      forge: 'real',
      env: { KANBAI_CONFIG: path.join(dir, 'config.json') },
    });
    expect(services.mode).toBe('real');
    const github = services.forgeProvider('github', 'github.com');
    expect({ forge: github.forge, host: github.host }).toEqual({
      forge: 'github',
      host: 'github.com',
    });
    expect(services.forgeProvider('gitlab', 'gitlab.com').forge).toBe('gitlab');
  });
});
