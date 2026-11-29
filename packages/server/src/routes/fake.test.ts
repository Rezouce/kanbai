import { describe, expect, it } from 'vitest';
import {
  BASE,
  HOST,
  ORIGIN,
  REPO,
  REPO_PATH,
  TASKS,
  errorOf,
  jsonOf,
  memoryConfig,
  testApi,
} from '../../test/api-harness.js';
import { createApp } from '../app.js';
import { createServices } from '../services.js';

const REACTIONS = `/api/fake/tasks/${HOST}/${REPO_PATH}/2/reactions`;

interface TaskBody {
  task: { ready: boolean; approvers: { valid: { user: string }[] } };
}

describe('POST /api/fake/tasks/:host/:path/:number/reactions', () => {
  it('adds a 👍 of another user that counts as an approval, in fake mode', async () => {
    const api = await testApi();
    // Read once, so that the reaction must clear the read cache to show.
    expect((await jsonOf<TaskBody>(await api.get(`${TASKS}/2`))).task.ready).toBe(false);

    const response = await api.send('POST', REACTIONS, { user: 'alice' });
    expect(response.status).toBe(200);

    const { task } = await jsonOf<TaskBody>(await api.get(`${TASKS}/2`));
    expect(task.approvers.valid.map((approval) => approval.user)).toEqual(['alice']);
    expect(task.ready).toBe(true);
  });

  it('refuses a repository that is not followed with 409 not-followed', async () => {
    const api = await testApi({ followed: false });
    const response = await api.send('POST', REACTIONS, { user: 'alice' });
    expect(response.status).toBe(409);
    expect((await errorOf(response)).code).toBe('not-followed');
  });

  it('is an unknown API route when KANBAI_FORGE is not fake', async () => {
    const requests: string[] = [];
    const services = await createServices({
      forge: 'real',
      config: memoryConfig([REPO]),
      env: {},
      fetch: (url) => {
        requests.push(url);
        return Promise.reject(new Error('no network in tests'));
      },
    });
    expect(services.fakeForges).toBeUndefined();
    const app = createApp({ services, log: () => undefined });

    const response = await app.request(`${BASE}${REACTIONS}`, {
      method: 'POST',
      headers: { origin: ORIGIN, 'content-type': 'application/json' },
      body: JSON.stringify({ user: 'alice' }),
    });
    expect(response.status).toBe(404);
    expect((await errorOf(response)).code).toBe('not-found');
    expect(requests).toEqual([]);
  });
});
