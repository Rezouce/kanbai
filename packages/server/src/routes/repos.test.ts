import { DEFAULT_REPO_RULES_YAML, MAX_UPLOAD_BYTES } from '@kanbai/core';
import { describe, expect, it, vi } from 'vitest';
import {
  BASE,
  HOST,
  ORIGIN,
  REPO,
  REPO_PATH,
  RULES_YAML,
  errorOf,
  jsonOf,
  testApi,
  type TestApi,
} from '../../test/api-harness.js';

describe('GET /api/repos', () => {
  it('lists the followed repositories with the state of their rules', async () => {
    const api = await testApi();
    const response = await api.get('/api/repos');
    expect(response.status).toBe(200);
    const { repos } = await jsonOf<{ repos: { repo: unknown; rules: { status: string } }[] }>(
      response,
    );
    expect(repos).toHaveLength(1);
    expect(repos[0]?.repo).toEqual(REPO);
    expect(repos[0]?.rules.status).toBe('ok');
  });

  it('reuses cached rules with ?cached=true and lists followed refs without forge reads on /followed', async () => {
    const api = await testApi();
    const followedRes = await api.get('/api/repos/followed');
    expect(followedRes.status).toBe(200);
    expect(await jsonOf(followedRes)).toEqual({ repos: [REPO] });

    const cachedRes = await api.get('/api/repos?cached=true');
    expect(cachedRes.status).toBe(200);
    const { repos } = await jsonOf<{ repos: { repo: unknown; rules: { status: string } }[] }>(
      cachedRes,
    );
    expect(repos[0]?.rules.status).toBe('ok');
  });

  it('reads the rules again without ?cached=true, and reuses them with it', async () => {
    const api = await testApi();
    const list = vi.spyOn(api.services.repositories, 'list');
    const listCached = vi.spyOn(api.services.repositories, 'listCached');

    await api.get('/api/repos');
    await api.get('/api/repos?cached=true');

    expect(list).toHaveBeenCalledTimes(1);
    expect(listCached).toHaveBeenCalledTimes(1);
  });

  it('answers /followed from the configuration, without reading the rules', async () => {
    const api = await testApi();
    const list = vi.spyOn(api.services.repositories, 'list');
    const listCached = vi.spyOn(api.services.repositories, 'listCached');
    const getRules = vi.spyOn(api.services.repositories, 'getRules');

    const response = await api.get('/api/repos/followed');

    expect(await jsonOf(response)).toEqual({ repos: [REPO] });
    expect(list).not.toHaveBeenCalled();
    expect(listCached).not.toHaveBeenCalled();
    expect(getRules).not.toHaveBeenCalled();
  });
});

describe('POST /api/repos', () => {
  it('follows a repository from its URL, saves it and answers 201', async () => {
    const api = await testApi({ followed: false });
    const response = await api.send('POST', '/api/repos', {
      url: `https://${HOST}/${REPO_PATH}.git`,
      forge: 'gitlab',
    });
    expect(response.status).toBe(201);
    const body = await jsonOf(response);
    expect(body).toMatchObject({ repo: REPO, alreadyFollowed: false });
    expect(body.rules).toMatchObject({ types: { bugfix: { storyPoints: 'optional' } } });
    expect((await api.services.config.read()).repos).toEqual([REPO]);
  });

  it('answers 200 when the repository is already followed', async () => {
    const api = await testApi();
    const response = await api.send('POST', '/api/repos', {
      url: `${HOST}/${REPO_PATH}`,
      forge: 'gitlab',
    });
    expect(response.status).toBe(200);
    expect(await jsonOf(response)).toMatchObject({ repo: REPO, alreadyFollowed: true });
  });

  it('refuses a repository without .kanbai.yaml with 422 and the default rules', async () => {
    const api = await testApi({ followed: false });
    const response = await api.send('POST', '/api/repos', {
      url: `${HOST}/group/no-rules`,
      forge: 'gitlab',
    });
    expect(response.status).toBe(422);
    const error = await errorOf(response);
    expect(error.code).toBe('missing-rules');
    expect(error.details).toMatchObject({
      file: '.kanbai.yaml',
      defaultBranch: 'main',
      defaultRules: DEFAULT_REPO_RULES_YAML,
    });
    expect((await api.services.config.read()).repos).toEqual([]);
  });

  it('refuses a self-hosted host without forge kind with 422 forge-required', async () => {
    const api = await testApi({ followed: false });
    const response = await api.send('POST', '/api/repos', { url: `${HOST}/${REPO_PATH}` });
    expect(response.status).toBe(422);
    expect(await errorOf(response)).toMatchObject({
      code: 'forge-required',
      details: { host: HOST },
    });
  });

  it('refuses what is not a repository URL with 422 invalid-repo-url', async () => {
    const api = await testApi({ followed: false });
    const response = await api.send('POST', '/api/repos', { url: 'acme/api' });
    expect(response.status).toBe(422);
    expect(await errorOf(response)).toMatchObject({
      code: 'invalid-repo-url',
      details: { input: 'acme/api' },
    });
  });

  it('refuses an scp-like URL whose host carries user info with 422 invalid-repo-url', async () => {
    const api = await testApi({ followed: false });
    const response = await api.send('POST', '/api/repos', {
      url: 'git@gitlab.com@evil.example:acme/api',
      forge: 'gitlab',
    });
    expect(response.status).toBe(422);
    expect(await errorOf(response)).toMatchObject({ code: 'invalid-repo-url' });
    expect((await api.services.config.read()).repos).toEqual([]);
  });

  it('refuses a body that does not match the schema with 400 invalid-request', async () => {
    const api = await testApi({ followed: false });
    const response = await api.send('POST', '/api/repos', { url: 12, forge: 'bitbucket' });
    expect(response.status).toBe(400);
    const error = await errorOf(response);
    expect(error.code).toBe('invalid-request');
    const details = error.details as { issues: { path: string }[] };
    expect(details.issues.map((issue) => issue.path)).toEqual(['json.url', 'json.forge']);
  });
});

describe('DELETE /api/repos/:host/:path', () => {
  it('unfollows a repository of a nested group, matching case-insensitively', async () => {
    const api = await testApi();
    const response = await api.send('DELETE', `/api/repos/${HOST.toUpperCase()}/Group/Sub/Web`);
    expect(response.status).toBe(200);
    expect(await jsonOf(response)).toEqual({ repo: REPO });
    expect((await api.services.config.read()).repos).toEqual([]);
  });

  it('refuses a repository that is not followed with 409 not-followed', async () => {
    const api = await testApi();
    const response = await api.send('DELETE', `/api/repos/${HOST}/group/other`);
    expect(response.status).toBe(409);
    expect(await errorOf(response)).toMatchObject({
      code: 'not-followed',
      details: { repo: { host: HOST, path: 'group/other' } },
    });
  });
});

describe('PATCH /api/repos/:host/:path', () => {
  it('names a repository, which GET /api/repos then lists, and removes the name', async () => {
    const api = await testApi();
    const response = await api.send('PATCH', `/api/repos/${HOST}/group/sub/web`, { name: 'Web' });
    expect(response.status).toBe(200);
    expect(await jsonOf(response)).toEqual({ repo: REPO, name: 'Web' });
    const listed = await jsonOf<{ repos: { name: string | null }[] }>(await api.get('/api/repos'));
    expect(listed.repos.map((entry) => entry.name)).toEqual(['Web']);

    const removed = await api.send('PATCH', `/api/repos/${HOST}/group/sub/web`, { name: null });
    expect(await jsonOf(removed)).toEqual({ repo: REPO, name: null });
  });
});

describe('GET /api/repos/names', () => {
  it('lists the display names of the configuration, without reading the forge', async () => {
    const api = await testApi();
    expect(await jsonOf(await api.get('/api/repos/names'))).toEqual({ names: [] });
    await api.send('PATCH', `/api/repos/${HOST}/group/sub/web`, { name: 'Web' });
    expect(await jsonOf(await api.get('/api/repos/names'))).toEqual({
      names: [{ host: HOST, path: 'group/sub/web', name: 'Web' }],
    });
  });
});

describe('GET /api/repos/:host/:path/users', () => {
  it('lists the users a task of a repository of a nested group can be assigned to', async () => {
    const api = await testApi();
    const response = await api.get(`/api/repos/${HOST}/${REPO_PATH}/users`);
    expect(response.status).toBe(200);
    expect(await jsonOf(response)).toMatchObject({ users: [{ login: 'me' }] });
  });

  it('refuses a repository that is not followed with 409 not-followed', async () => {
    const api = await testApi({ followed: false });
    const response = await api.get(`/api/repos/${HOST}/${REPO_PATH}/users`);
    expect(response.status).toBe(409);
    expect((await errorOf(response)).code).toBe('not-followed');
  });
});

describe('POST /api/repos/:host/:path/uploads', () => {
  const UPLOADS = `/api/repos/${HOST}/${REPO_PATH}/uploads`;

  function upload(api: TestApi, form: FormData, path = UPLOADS): Promise<Response> {
    return Promise.resolve(
      api.app.request(`${BASE}${path}`, {
        method: 'POST',
        headers: { origin: ORIGIN },
        body: form,
      }),
    );
  }

  function fileForm(name = 'login screen.png', content = 'png', type = 'image/png'): FormData {
    const form = new FormData();
    form.append('file', new File([content], name, { type }));
    return form;
  }

  it('stores the file on the forge of a nested group, and answers 201 with its Markdown', async () => {
    const api = await testApi();
    const response = await upload(api, fileForm());
    expect(response.status).toBe(201);
    const secret = '00000000000000000000000000000001';
    const { file } = await jsonOf<{ file: Record<string, string> }>(response);
    // Opened under the project id, as GitLab serves uploads, not under the project path.
    expect(file.uploadsUrl).toMatch(new RegExp(`^https://${HOST}/-/project/[0-9]+$`));
    expect(file).toEqual({
      name: 'login_screen.png',
      url: `${file.uploadsUrl ?? ''}/uploads/${secret}/login_screen.png`,
      uploadsUrl: file.uploadsUrl,
      markdown: `![login_screen](/uploads/${secret}/login_screen.png)`,
    });
    const [stored] = api.services.fakeForges?.('gitlab', HOST).listUploads(REPO_PATH) ?? [];
    expect(stored?.contentType).toBe('image/png');
    expect(new TextDecoder().decode(stored?.content)).toBe('png');
  });

  it('refuses a GitHub repository with 422 uploads-unsupported', async () => {
    const api = await testApi({
      seed: { repos: [{ path: 'acme/api', files: { '.kanbai.yaml': RULES_YAML } }] },
    });
    await api.services.config.write({
      version: 1,
      repos: [{ forge: 'github', host: 'github.com', path: 'acme/api' }],
    });
    const response = await upload(api, fileForm(), '/api/repos/github.com/acme/api/uploads');
    expect(response.status).toBe(422);
    expect(await errorOf(response)).toMatchObject({
      code: 'uploads-unsupported',
      details: { forge: 'github' },
    });
  });

  it('refuses an empty file with 422 invalid-file', async () => {
    const api = await testApi();
    const response = await upload(api, fileForm('empty.txt', '', 'text/plain'));
    expect(response.status).toBe(422);
    expect((await errorOf(response)).code).toBe('invalid-file');
  });

  it('refuses a request without file with 400, and a repository not followed with 409', async () => {
    const api = await testApi();
    const form = new FormData();
    form.append('file', 'not a file');
    const missing = await upload(api, form);
    expect(missing.status).toBe(400);
    expect((await errorOf(missing)).code).toBe('invalid-request');

    const unknown = await upload(api, fileForm(), `/api/repos/${HOST}/group/other/uploads`);
    expect(unknown.status).toBe(409);
    expect((await errorOf(unknown)).code).toBe('not-followed');
  });

  it('refuses a body over the size limit with 413 file-too-large, before reading it', async () => {
    const api = await testApi();
    const response = await Promise.resolve(
      api.app.request(`${BASE}${UPLOADS}`, {
        method: 'POST',
        headers: {
          origin: ORIGIN,
          'content-type': 'multipart/form-data; boundary=x',
          'content-length': String(MAX_UPLOAD_BYTES * 2),
        },
        body: 'x',
      }),
    );
    expect(response.status).toBe(413);
    expect((await errorOf(response)).code).toBe('file-too-large');
  });
});
