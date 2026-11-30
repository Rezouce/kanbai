import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { DEFAULT_REPO_RULES_YAML } from '@kanbai/core';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { createTokenProvider, type ExecFileLike } from './auth/token.js';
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

  it('reads the rules and builds new forge clients again after refresh, in real mode', async () => {
    const ruleReads: string[] = [];
    const fetch = (url: string, init: RequestInit): Promise<Response> => {
      const { pathname } = new URL(url);
      if (pathname === '/repos/acme/api') {
        return Promise.resolve(
          Response.json({
            full_name: 'acme/api',
            default_branch: 'main',
            html_url: 'https://github.com/acme/api',
          }),
        );
      }
      if (pathname === '/repos/acme/api/contents/.kanbai.yaml') {
        ruleReads.push(new Headers(init.headers).get('authorization') ?? '');
        return Promise.resolve(
          Response.json({
            type: 'file',
            encoding: 'base64',
            content: Buffer.from(DEFAULT_REPO_RULES_YAML).toString('base64'),
          }),
        );
      }
      if (pathname === '/repos/acme/api/labels' && init.method === 'POST') {
        return Promise.resolve(Response.json(JSON.parse(init.body as string), { status: 201 }));
      }
      if (pathname === '/repos/acme/api/labels') {
        return Promise.resolve(Response.json([]));
      }
      return Promise.resolve(Response.json({ message: `Unexpected ${url}` }, { status: 501 }));
    };
    const repo = { forge: 'github', host: 'github.com', path: 'acme/api' } as const;
    const services = await createServices({
      forge: 'real',
      fetch,
      env: { KANBAI_TOKEN_GITHUB_COM: 'secret-token' },
      config: {
        read: () => Promise.resolve({ version: 1, repos: [repo] }),
        write: () => Promise.resolve(),
      },
    });
    const before = services.forgeProvider('github', 'github.com');

    await services.repositories.getRules(repo);
    await services.repositories.getRules(repo);
    expect(ruleReads).toEqual(['Bearer secret-token']);

    services.refresh();
    await expect(services.repositories.getRules(repo)).resolves.toMatchObject({ ok: true });
    expect(ruleReads).toEqual(['Bearer secret-token', 'Bearer secret-token']);
    expect(services.forgeProvider('github', 'github.com')).not.toBe(before);
  });

  it('keeps the fake forge and its changes across refresh, in fake mode', async () => {
    const services = await createServices({
      forge: 'fake',
      seedFile: await writeSeed({
        repos: [{ path: 'acme/api', files: { '.kanbai.yaml': DEFAULT_REPO_RULES_YAML } }],
      }),
      env: { KANBAI_CONFIG: path.join(dir, 'config.json') },
    });
    const forge = services.forgeProvider('github', 'github.com');
    await forge.createIssue('acme/api', { title: 'Kept', body: '', labels: [] });
    services.refresh();
    expect(services.forgeProvider('github', 'github.com')).toBe(forge);
    const issues = await forge.listOpenIssues('acme/api');
    expect(issues.map((issue) => issue.title)).toEqual(['Kept']);
  });

  it('asks gh for the token again after refresh, so a new login takes effect', async () => {
    const tokens = ['token-1', 'token-2'];
    const execFile: ExecFileLike = (_file, _args, _options, callback) =>
      callback(
        null,
        `${tokens.shift() ?? 'none'}
`,
        '',
      );
    const authorizations: string[] = [];
    const services = await createServices({
      forge: 'real',
      env: {},
      tokenProvider: createTokenProvider({ execFile, env: {} }),
      fetch: (_url, init) => {
        authorizations.push(new Headers(init.headers).get('authorization') ?? '');
        return Promise.resolve(Response.json({ id: 1, login: 'alice', avatar_url: '' }));
      },
      config: {
        read: () => Promise.resolve({ version: 1, repos: [] }),
        write: () => Promise.resolve(),
      },
    });
    const me = () => services.forgeProvider('github', 'github.com').getCurrentUser();

    await me();
    await me();
    services.refresh();
    await me();
    expect(authorizations).toEqual(['Bearer token-1', 'Bearer token-1', 'Bearer token-2']);
  });
});
